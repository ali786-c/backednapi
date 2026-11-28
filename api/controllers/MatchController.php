<?php
// 60Score / STUMPS Backend - MatchController
// Manages match creation, live scoreboard feed, scorecard telemetry, and strictly enforces creator-only scoring permissions.

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/TournamentController.php';

class MatchController {

    private static function summarizeMatchRow(array $row): array {
        $payload = json_decode($row['match_payload'] ?? '{}', true);
        if (!is_array($payload)) {
            $payload = [];
        }

        $ballsPerOver = max(1, (int)($row['balls_per_over'] ?? $payload['ballsPerOver'] ?? 6));
        $inningsSummary = [];
        if (!empty($payload['innings']) && is_array($payload['innings'])) {
            foreach ($payload['innings'] as $inn) {
                if (!is_array($inn)) continue;
                $runs = (int)($inn['totalRuns'] ?? $inn['total_runs'] ?? 0);
                $wkts = (int)($inn['wickets'] ?? 0);
                $legalBalls = (int)($inn['legalBalls'] ?? $inn['legal_balls'] ?? 0);
                $oversText = intdiv($legalBalls, $ballsPerOver) . '.' . ($legalBalls % $ballsPerOver);
                $crr = $legalBalls > 0 ? round(($runs * $ballsPerOver) / $legalBalls, 2) : 0.0;
                $inningsSummary[] = [
                    'batting_team_id' => (string)($inn['battingTeamId'] ?? $inn['batting_team_id'] ?? ''),
                    'total_runs' => $runs,
                    'wickets' => $wkts,
                    'legal_balls' => $legalBalls,
                    'overs_text' => $oversText,
                    'crr' => $crr,
                    'target' => (int)($inn['target'] ?? 0),
                ];
            }
        }

        return [
            'id' => $row['id'],
            'tournament_id' => $row['tournament_id'] ?? null,
            'creator_id' => $row['creator_id'] ?? '',
            'creator_code' => $row['creator_code'] ?? '',
            'creator_name' => $row['creator_name'] ?? '',
            'team_a_id' => $row['team_a_id'] ?? '',
            'team_b_id' => $row['team_b_id'] ?? '',
            'team_a_name' => $row['team_a_name'] ?? 'Team A',
            'team_b_name' => $row['team_b_name'] ?? 'Team B',
            'team_a_logo' => !empty($row['team_a_logo']) ? $row['team_a_logo'] : ($payload['teamALogo'] ?? ''),
            'team_b_logo' => !empty($row['team_b_logo']) ? $row['team_b_logo'] : ($payload['teamBLogo'] ?? ''),
            'team_a_code' => !empty($row['team_a_code']) ? $row['team_a_code'] : ($payload['teamACode'] ?? ''),
            'team_b_code' => !empty($row['team_b_code']) ? $row['team_b_code'] : ($payload['teamBCode'] ?? ''),
            'match_title' => $row['match_title'] ?? '',
            'overs_limit' => (int)($row['overs_limit'] ?? 20),
            'balls_per_over' => $ballsPerOver,
            'venue' => $row['venue'] ?? '',
            'date_iso' => $row['date_iso'] ?? '',
            'status' => $row['status'] ?? 'live',
            'stage' => $row['stage'] ?? 'league',
            'result_text' => $row['result_text'] ?? '',
            'ball_type' => $row['ball_type'] ?? 'Tennis Ball',
            'innings_summary' => $inningsSummary,
            'updated_at_epoch' => (int)($row['updated_at_epoch'] ?? 0),
            'updated_at' => $row['updated_at'] ?? '',
        ];
    }

    private static function fetchTeamWithSquad(PDO $pdo, string $teamId, string $fallbackName, bool $includePhotos = true): array {
        $stmtT = $pdo->prepare("SELECT * FROM teams WHERE id = ? LIMIT 1");
        $stmtT->execute([$teamId]);
        $tRow = $stmtT->fetch();

        if ($tRow && !empty($tRow['team_payload'])) {
            $decoded = json_decode($tRow['team_payload'], true);
            if (is_array($decoded) && !empty($decoded['id'])) {
                if (!$includePhotos && !empty($decoded['players']) && is_array($decoded['players'])) {
                    foreach ($decoded['players'] as &$pl) {
                        unset($pl['photoBase64'], $pl['photo_base64']);
                    }
                }
                return $decoded;
            }
        }

        $stmtTP = $pdo->prepare("SELECT p.id, p.name, p.jersey_number, p.role, p.batting_style, p.bowling_style, p.user_code, p.is_verified, p.city" . ($includePhotos ? ", p.photo_base64" : "") . ", tp.jersey_no as tp_jersey, tp.role as tp_role, tp.is_captain, tp.is_vice_captain, tp.is_keeper
            FROM team_players tp
            JOIN players p ON tp.player_id = p.id
            WHERE tp.team_id = ?");
        $stmtTP->execute([$teamId]);
        $squad = [];
        foreach ($stmtTP->fetchAll() as $sp) {
            $squad[] = [
                'id' => $sp['id'],
                'name' => $sp['name'],
                'jerseyNo' => (int)($sp['tp_jersey'] ?? $sp['jersey_number'] ?? 0),
                'role' => $sp['tp_role'] ?? $sp['role'] ?? 'Batter',
                'battingStyle' => $sp['batting_style'] ?? 'Right-hand',
                'bowlingStyle' => $sp['bowling_style'] ?? 'None',
                'isCaptain' => (bool)$sp['is_captain'],
                'isViceCaptain' => (bool)$sp['is_vice_captain'],
                'isKeeper' => (bool)$sp['is_keeper'],
                'photoBase64' => $includePhotos ? ($sp['photo_base64'] ?? '') : '',
                'isVerified' => (bool)$sp['is_verified'],
                'userCode' => $sp['user_code'],
                'city' => $sp['city'] ?? '',
            ];
        }

        return [
            'id' => $teamId,
            'name' => $tRow['name'] ?? $fallbackName,
            'logo' => $tRow['logo_base64'] ?? '',
            'shortCode' => $tRow['short_name'] ?? '',
            'players' => $squad,
        ];
    }

    public static function feed(): void {
        TournamentController::purgeOrphanMatches();
        $pdo = Database::getConnection();
        $limit = min(30, max(5, (int)($_GET['limit'] ?? 15)));

        $stmtLive = $pdo->prepare("SELECT m.*,
                COALESCE(ta.logo_base64, '') AS team_a_logo,
                COALESCE(ta.short_name, '') AS team_a_code,
                COALESCE(tb.logo_base64, '') AS team_b_logo,
                COALESCE(tb.short_name, '') AS team_b_code
            FROM matches m 
            LEFT JOIN tournaments t ON m.tournament_id = t.id 
            LEFT JOIN teams ta ON m.team_a_id = ta.id
            LEFT JOIN teams tb ON m.team_b_id = tb.id
            WHERE m.status = 'live' 
            AND (m.tournament_id IS NULL OR m.tournament_id = '' OR t.id IS NOT NULL)
            ORDER BY m.updated_at_epoch DESC, m.updated_at DESC LIMIT ?");
        $stmtLive->execute([$limit]);
        $live = array_map([self::class, 'summarizeMatchRow'], $stmtLive->fetchAll());

        $stmtRecent = $pdo->prepare("SELECT m.*,
                COALESCE(ta.logo_base64, '') AS team_a_logo,
                COALESCE(ta.short_name, '') AS team_a_code,
                COALESCE(tb.logo_base64, '') AS team_b_logo,
                COALESCE(tb.short_name, '') AS team_b_code
            FROM matches m 
            LEFT JOIN tournaments t ON m.tournament_id = t.id 
            LEFT JOIN teams ta ON m.team_a_id = ta.id
            LEFT JOIN teams tb ON m.team_b_id = tb.id
            WHERE m.status IN ('completed', 'noResult') 
            AND (m.tournament_id IS NULL OR m.tournament_id = '' OR t.id IS NOT NULL)
            ORDER BY m.updated_at_epoch DESC, m.updated_at DESC LIMIT ?");
        $stmtRecent->execute([$limit]);
        $recent = array_map([self::class, 'summarizeMatchRow'], $stmtRecent->fetchAll());

        $liveCount = (int)$pdo->query("SELECT COUNT(*) FROM matches m 
            LEFT JOIN tournaments t ON m.tournament_id = t.id 
            WHERE m.status = 'live' 
            AND (m.tournament_id IS NULL OR m.tournament_id = '' OR t.id IS NOT NULL)")->fetchColumn();

        Response::success([
            'live' => $live,
            'recent' => $recent,
            'live_count' => $liveCount,
            'server_time' => (int)round(microtime(true) * 1000),
        ]);
    }

    public static function listLive(): void {
        TournamentController::purgeOrphanMatches();
        $pdo = Database::getConnection();
        $stmt = $pdo->query("SELECT m.*,
                COALESCE(ta.logo_base64, '') AS team_a_logo,
                COALESCE(ta.short_name, '') AS team_a_code,
                COALESCE(tb.logo_base64, '') AS team_b_logo,
                COALESCE(tb.short_name, '') AS team_b_code
            FROM matches m 
            LEFT JOIN tournaments t ON m.tournament_id = t.id 
            LEFT JOIN teams ta ON m.team_a_id = ta.id
            LEFT JOIN teams tb ON m.team_b_id = tb.id
            WHERE m.status = 'live' 
            AND (m.tournament_id IS NULL OR m.tournament_id = '' OR t.id IS NOT NULL)
            ORDER BY m.updated_at_epoch DESC, m.updated_at DESC LIMIT 50");
        $liveMatches = array_map([self::class, 'summarizeMatchRow'], $stmt->fetchAll());

        Response::success($liveMatches);
    }

    public static function listAll(): void {
        TournamentController::purgeOrphanMatches();
        $pdo = Database::getConnection();
        $status = $_GET['status'] ?? null;
        $limit = min(100, max(10, (int)($_GET['limit'] ?? 30)));

        if ($status) {
            $stmt = $pdo->prepare("SELECT m.*,
                    COALESCE(ta.logo_base64, '') AS team_a_logo,
                    COALESCE(ta.short_name, '') AS team_a_code,
                    COALESCE(tb.logo_base64, '') AS team_b_logo,
                    COALESCE(tb.short_name, '') AS team_b_code
                FROM matches m 
                LEFT JOIN tournaments t ON m.tournament_id = t.id 
                LEFT JOIN teams ta ON m.team_a_id = ta.id
                LEFT JOIN teams tb ON m.team_b_id = tb.id
                WHERE m.status = ? 
                AND (m.tournament_id IS NULL OR m.tournament_id = '' OR t.id IS NOT NULL)
                ORDER BY m.updated_at_epoch DESC, m.updated_at DESC LIMIT ?");
            $stmt->execute([$status, $limit]);
        } else {
            $stmt = $pdo->prepare("SELECT m.*,
                    COALESCE(ta.logo_base64, '') AS team_a_logo,
                    COALESCE(ta.short_name, '') AS team_a_code,
                    COALESCE(tb.logo_base64, '') AS team_b_logo,
                    COALESCE(tb.short_name, '') AS team_b_code
                FROM matches m 
                LEFT JOIN tournaments t ON m.tournament_id = t.id 
                LEFT JOIN teams ta ON m.team_a_id = ta.id
                LEFT JOIN teams tb ON m.team_b_id = tb.id
                WHERE (m.tournament_id IS NULL OR m.tournament_id = '' OR t.id IS NOT NULL)
                ORDER BY m.updated_at_epoch DESC, m.updated_at DESC LIMIT ?");
            $stmt->execute([$limit]);
        }

        Response::success(array_map([self::class, 'summarizeMatchRow'], $stmt->fetchAll()));
    }

    public static function delete(string $id): void {
        $user = AuthMiddleware::authenticate(true);
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("SELECT id, creator_id, creator_name, tournament_id FROM matches WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $match = $stmt->fetch();

        if (!$match) {
            Response::notFound('Match not found');
        }

        $isTournamentOwner = false;
        if (!empty($match['tournament_id'])) {
            $stmtT = $pdo->prepare("SELECT owner_uid FROM tournaments WHERE id = ? LIMIT 1");
            $stmtT->execute([$match['tournament_id']]);
            $tRow = $stmtT->fetch();
            if ($tRow && $tRow['owner_uid'] === $user['uid']) {
                $isTournamentOwner = true;
            }
        }

        if ($match['creator_id'] !== $user['uid'] && !$isTournamentOwner && $user['role'] !== 'admin') {
            Response::forbidden('Only the match creator or tournament organizer can delete this match.');
        }

        $nowEpoch = (int)round(microtime(true) * 1000);
        $stmtTomb = $pdo->prepare("INSERT INTO tombstones (doc_id, entity_kind, entity_id, owner_uid, deleted_at_epoch, device_id)
            VALUES (?, 'match', ?, ?, ?, 'server')
            ON DUPLICATE KEY UPDATE deleted_at_epoch = GREATEST(deleted_at_epoch, VALUES(deleted_at_epoch))");
        $stmtTomb->execute([$user['uid'] . '|match__' . $id, $id, $user['uid'], $nowEpoch]);

        $del = $pdo->prepare("DELETE FROM matches WHERE id = ?");
        $del->execute([$id]);

        Response::success(['id' => $id], 'Match deleted successfully');
    }

    public static function getDetail(string $id): void {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM matches WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $match = $stmt->fetch();

        if (!$match) {
            Response::notFound('Match not found');
        }

        // Decode payload JSON for rich client hydration
        $payload = json_decode($match['match_payload'] ?? '{}', true);
        if (!is_array($payload)) {
            $payload = [];
        }

        // Attach team & squad records so spectators see real team and player names
        $teams = [
            self::fetchTeamWithSquad($pdo, (string)$match['team_a_id'], (string)$match['team_a_name'], false),
            self::fetchTeamWithSquad($pdo, (string)$match['team_b_id'], (string)$match['team_b_name'], false),
        ];

        // Check if viewing user is the creator
        $currentUser = AuthMiddleware::authenticate(false);
        $isCreator = $currentUser && ($currentUser['uid'] === $match['creator_id'] || $currentUser['role'] === 'admin');

        Response::success([
            'id' => $match['id'],
            'tournament_id' => $match['tournament_id'],
            'creator_id' => $match['creator_id'],
            'creator_name' => $match['creator_name'],
            'creator_code' => $match['creator_code'],
            'is_current_user_creator' => $isCreator,
            'team_a_id' => $match['team_a_id'],
            'team_b_id' => $match['team_b_id'],
            'team_a_name' => $match['team_a_name'],
            'team_b_name' => $match['team_b_name'],
            'overs_limit' => (int)$match['overs_limit'],
            'balls_per_over' => (int)$match['balls_per_over'],
            'venue' => $match['venue'],
            'date_iso' => $match['date_iso'],
            'status' => $match['status'],
            'result_text' => $match['result_text'],
            'man_of_match_id' => $match['man_of_match_id'],
            'payload' => $payload,
            'teams' => $teams,
            'updated_at' => $match['updated_at']
        ]);
    }

    public static function create(array $input): void {
        $user = AuthMiddleware::authenticate(true);

        $id = trim($input['id'] ?? '') ?: ('m_' . bin2hex(random_bytes(8)));
        $teamAId = trim($input['team_a_id'] ?? '');
        $teamBId = trim($input['team_b_id'] ?? '');
        $teamAName = trim($input['team_a_name'] ?? 'Team A');
        $teamBName = trim($input['team_b_name'] ?? 'Team B');
        $oversLimit = (int)($input['overs_limit'] ?? 20);
        $ballsPerOver = (int)($input['balls_per_over'] ?? 6);
        $venue = trim($input['venue'] ?? '');
        $dateIso = trim($input['date_iso'] ?? date('c'));
        $tossWinnerId = trim($input['toss_winner_id'] ?? '');
        $tossDecision = trim($input['toss_decision'] ?? 'bat');
        $tournamentId = !empty($input['tournament_id']) ? trim($input['tournament_id']) : null;
        $matchTitle = trim($input['match_title'] ?? '');
        $ballType = trim($input['ball_type'] ?? 'Tennis Ball');

        $payload = json_encode($input['payload'] ?? $input, JSON_UNESCAPED_UNICODE);

        $pdo = Database::getConnection();

        // SECURITY GUARD: User cannot attach match to a tournament they do not own
        if ($tournamentId !== null) {
            $stmtTourn = $pdo->prepare("SELECT owner_uid FROM tournaments WHERE id = ? LIMIT 1");
            $stmtTourn->execute([$tournamentId]);
            $tournRow = $stmtTourn->fetch();
            if ($tournRow && $tournRow['owner_uid'] !== $user['uid'] && $user['role'] !== 'admin') {
                Response::forbidden("Unauthorized: You do not own tournament {$tournamentId}.");
            }
        }
        $stmt = $pdo->prepare("INSERT INTO matches 
            (id, tournament_id, creator_id, creator_code, creator_name, team_a_id, team_b_id, team_a_name, team_b_name, overs_limit, balls_per_over, venue, date_iso, toss_winner_id, toss_decision, status, match_title, ball_type, match_payload, updated_at_epoch)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'live', ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                status = VALUES(status), 
                match_payload = VALUES(match_payload), 
                updated_at_epoch = VALUES(updated_at_epoch)");

        $epoch = round(microtime(true) * 1000);
        $stmt->execute([
            $id, $tournamentId, $user['uid'], $user['user_code'], $user['name'],
            $teamAId, $teamBId, $teamAName, $teamBName,
            $oversLimit, $ballsPerOver, $venue, $dateIso,
            $tossWinnerId, $tossDecision,
            $matchTitle, $ballType, $payload, $epoch
        ]);

        Response::success([
            'id' => $id,
            'creator_id' => $user['uid'],
            'creator_name' => $user['name']
        ], 'Match created successfully', 201);
    }

    public static function update(string $id, array $input): void {
        $user = AuthMiddleware::authenticate(true);
        $pdo = Database::getConnection();

        // 1. Verify Match Existence & Creator Rights
        $stmt = $pdo->prepare("SELECT creator_id, creator_name, status FROM matches WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();

        if (!$existing) {
            Response::notFound('Match not found');
        }

        // STRICT SCORER AUTHORIZATION GUARD
        if ($existing['creator_id'] !== $user['uid'] && $user['role'] !== 'admin') {
            Response::forbidden("Unauthorized: Only the match creator ({$existing['creator_name']}) can score or update this match.");
        }

        $status = $input['status'] ?? $existing['status'];
        $resultText = $input['result_text'] ?? '';
        $manOfMatchId = $input['man_of_match_id'] ?? null;
        $payload = json_encode($input['payload'] ?? $input, JSON_UNESCAPED_UNICODE);
        $epoch = (int)($input['updated_at_epoch'] ?? round(microtime(true) * 1000));

        $update = $pdo->prepare("UPDATE matches SET 
            status = ?, 
            result_text = ?, 
            man_of_match_id = ?, 
            match_payload = ?, 
            updated_at_epoch = ? 
            WHERE id = ?");
        $update->execute([$status, $resultText, $manOfMatchId, $payload, $epoch, $id]);

        Response::success(['id' => $id, 'status' => $status], 'Match updated successfully');
    }

    /**
     * Ultra-fast real-time live score push (called directly on each ball by scorer or offline flush queue)
     * Performs instant upsert and sets updated_at_epoch so all spectator devices sync within 50ms.
     */
    public static function pushLiveScore(string $id, array $input): void {
        $user = AuthMiddleware::authenticate(true);
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("SELECT id, creator_id, creator_name, status, match_payload FROM matches WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();

        $epoch = (int)($input['updated_at_epoch'] ?? round(microtime(true) * 1000));
        $status = $input['status'] ?? ($existing ? $existing['status'] : 'live');
        $resultText = $input['result_text'] ?? ($input['resultText'] ?? '');
        $manOfMatchId = $input['man_of_match_id'] ?? ($input['manOfMatchId'] ?? null);

        $payloadData = $input['payload'] ?? $input;
        if (!is_array($payloadData)) {
            $payloadData = [];
        }

        // Count total events for deterministic versioning
        $eventsCount = 0;
        if (!empty($payloadData['innings']) && is_array($payloadData['innings'])) {
            foreach ($payloadData['innings'] as $inn) {
                if (!empty($inn['events']) && is_array($inn['events'])) {
                    $eventsCount += count($inn['events']);
                }
            }
        }

        $revision = (int)($input['revision'] ?? ($payloadData['revision'] ?? 0));
        if ($revision <= 0) {
            $prevPayload = json_decode($existing['match_payload'] ?? '{}', true);
            $prevRev = is_array($prevPayload) ? (int)($prevPayload['revision'] ?? 0) : 0;
            $revision = max($prevRev + 1, $eventsCount);
        }
        $payloadData['revision'] = $revision;
        $payloadData['status'] = $status;
        $payloadData['resultText'] = $resultText;
        $payloadData['updatedAtEpoch'] = $epoch;
        $payloadStr = json_encode($payloadData, JSON_UNESCAPED_UNICODE);

        if ($existing) {
            // Authorized scorer or creator or admin check
            if ($existing['creator_id'] !== $user['uid'] && $user['role'] !== 'admin') {
                Response::forbidden("Unauthorized: Only the match creator ({$existing['creator_name']}) can update live scores.");
            }

            $teamAId = (string)($input['team_a_id'] ?? ($input['teamAId'] ?? ($existing['team_a_id'] ?? '')));
            $teamBId = (string)($input['team_b_id'] ?? ($input['teamBId'] ?? ($existing['team_b_id'] ?? '')));
            $teamAName = (string)($input['team_a_name'] ?? ($input['teamAName'] ?? ($existing['team_a_name'] ?? 'Team A')));
            $teamBName = (string)($input['team_b_name'] ?? ($input['teamBName'] ?? ($existing['team_b_name'] ?? 'Team B')));

            $update = $pdo->prepare("UPDATE matches SET 
                team_a_id = COALESCE(NULLIF(?, ''), team_a_id),
                team_b_id = COALESCE(NULLIF(?, ''), team_b_id),
                team_a_name = COALESCE(NULLIF(?, ''), team_a_name),
                team_b_name = COALESCE(NULLIF(?, ''), team_b_name),
                status = ?, 
                result_text = ?, 
                man_of_match_id = ?, 
                match_payload = ?, 
                updated_at_epoch = ? 
                WHERE id = ?");
            $update->execute([$teamAId, $teamBId, $teamAName, $teamBName, $status, $resultText, $manOfMatchId, $payloadStr, $epoch, $id]);
        } else {
            // First live push: upsert match directly with provided metadata
            $tournId = !empty($input['tournament_id']) ? (string)$input['tournament_id'] : (!empty($input['tournamentId']) ? (string)$input['tournamentId'] : null);
            if ($tournId !== null) {
                $stmtTourn = $pdo->prepare("SELECT owner_uid FROM tournaments WHERE id = ? LIMIT 1");
                $stmtTourn->execute([$tournId]);
                $tournRow = $stmtTourn->fetch();
                if ($tournRow && $tournRow['owner_uid'] !== $user['uid'] && $user['role'] !== 'admin') {
                    $tournId = null; // Unlink foreign tournament
                }
            }
            $teamAId = (string)($input['team_a_id'] ?? ($input['teamAId'] ?? 'teamA'));
            $teamBId = (string)($input['team_b_id'] ?? ($input['teamBId'] ?? 'teamB'));
            $teamAName = (string)($input['team_a_name'] ?? ($input['teamAName'] ?? 'Team A'));
            $teamBName = (string)($input['team_b_name'] ?? ($input['teamBName'] ?? 'Team B'));
            $overs = (int)($input['overs_limit'] ?? ($input['oversLimit'] ?? 20));
            $balls = (int)($input['balls_per_over'] ?? ($input['ballsPerOver'] ?? 6));
            $venue = (string)($input['venue'] ?? '');
            $dateIso = (string)($input['date_iso'] ?? ($input['dateIso'] ?? date('c')));
            $tossWin = (string)($input['toss_winner_id'] ?? ($input['tossWinnerId'] ?? ''));
            $tossDec = ($input['toss_decision'] ?? ($input['tossDecision'] ?? 'bat')) === 'bowl' ? 'bowl' : 'bat';
            $mTitle = (string)($input['match_title'] ?? ($input['matchTitle'] ?? ''));
            $ballType = (string)($input['ball_type'] ?? ($input['ballType'] ?? 'Tennis Ball'));
            $stage = (string)($input['stage'] ?? 'league');

            $insert = $pdo->prepare("INSERT INTO matches 
                (id, tournament_id, creator_id, creator_code, creator_name, team_a_id, team_b_id, team_a_name, team_b_name, overs_limit, balls_per_over, venue, date_iso, toss_winner_id, toss_decision, status, stage, result_text, man_of_match_id, match_title, ball_type, match_payload, updated_at_epoch)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE 
                    status = VALUES(status), 
                    result_text = VALUES(result_text),
                    man_of_match_id = VALUES(man_of_match_id),
                    match_payload = VALUES(match_payload), 
                    updated_at_epoch = VALUES(updated_at_epoch)");
            $insert->execute([
                $id, $tournId, $user['uid'], $user['user_code'], $user['name'],
                $teamAId, $teamBId, $teamAName, $teamBName,
                $overs, $balls, $venue, $dateIso,
                $tossWin, $tossDec, $status, $stage,
                $resultText, $manOfMatchId, $mTitle, $ballType,
                $payloadStr, $epoch
            ]);
        }

        // Upsert teams if included in live-push so spectators immediately see team logos & codes
        if (!empty($input['teams']) && is_array($input['teams'])) {
            $stmtUpsertTeam = $pdo->prepare("INSERT INTO teams
                (id, name, short_name, color_hex, logo_base64, creator_id, team_payload, updated_at_epoch)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    short_name = COALESCE(NULLIF(VALUES(short_name), ''), short_name),
                    logo_base64 = COALESCE(NULLIF(VALUES(logo_base64), ''), logo_base64),
                    team_payload = VALUES(team_payload),
                    updated_at_epoch = GREATEST(updated_at_epoch, VALUES(updated_at_epoch))");
            foreach ($input['teams'] as $tItem) {
                if (!is_array($tItem)) continue;
                $tid = trim((string)($tItem['id'] ?? ''));
                if ($tid === '') continue;
                $tName = trim((string)($tItem['name'] ?? 'Team'));
                $tShort = trim((string)($tItem['shortCode'] ?? $tItem['shortName'] ?? strtoupper(substr($tName, 0, 3))));
                $tColor = (string)($tItem['color'] ?? '#00261B');
                $tLogo = !empty($tItem['logo']) ? (string)$tItem['logo'] : (!empty($tItem['logoBase64']) ? (string)$tItem['logoBase64'] : null);
                $tPayload = json_encode($tItem, JSON_UNESCAPED_UNICODE);
                $stmtUpsertTeam->execute([$tid, $tName, $tShort, $tColor, $tLogo, $user['uid'], $tPayload, $epoch]);
            }
        }

        Response::success([
            'id' => $id,
            'status' => $status,
            'revision' => $revision,
            'events_count' => $eventsCount,
            'updated_at_epoch' => $epoch
        ], 'Live score pushed successfully');
    }

    /**
     * Fast live state endpoint with delta caching (checks if modified since epoch or revision/events)
     */
    public static function getLiveState(string $id): void {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, tournament_id, creator_id, creator_name, creator_code, team_a_id, team_b_id, team_a_name, team_b_name, overs_limit, balls_per_over, venue, date_iso, status, result_text, man_of_match_id, match_payload, updated_at_epoch FROM matches WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $match = $stmt->fetch();

        if (!$match) {
            Response::notFound('Match not found');
        }

        $serverEpoch = (int)($match['updated_at_epoch'] ?? 0);
        $since = isset($_GET['since']) ? (int)$_GET['since'] : 0;
        $clientRevision = isset($_GET['revision']) ? (int)$_GET['revision'] : 0;
        $clientEvents = isset($_GET['events']) ? (int)$_GET['events'] : -1;

        $payload = json_decode($match['match_payload'] ?? '{}', true);
        if (!is_array($payload)) {
            $payload = [];
        }

        $serverEventsCount = 0;
        if (!empty($payload['innings']) && is_array($payload['innings'])) {
            foreach ($payload['innings'] as $inn) {
                if (!empty($inn['events']) && is_array($inn['events'])) {
                    $serverEventsCount += count($inn['events']);
                }
            }
        }
        $serverRevision = (int)($payload['revision'] ?? $serverEventsCount);

        // Always synchronize top-level status and result text into payload so client never gets desynced
        $payload['status'] = $match['status'];
        $payload['resultText'] = $match['result_text'] ?? ($payload['resultText'] ?? '');

        // Check delta: if client has latest revision and events, avoid large payload
        if ($clientEvents >= 0 && $clientRevision > 0) {
            if ($serverEventsCount <= $clientEvents && $serverRevision <= $clientRevision && ($since <= 0 || $serverEpoch <= $since)) {
                Response::success([
                    'id' => $id,
                    'status' => $match['status'],
                    'modified' => false,
                    'revision' => $serverRevision,
                    'events_count' => $serverEventsCount,
                    'updated_at_epoch' => $serverEpoch
                ], 'No changes');
            }
        } elseif ($since > 0 && $serverEpoch <= $since) {
            Response::success([
                'id' => $id,
                'status' => $match['status'],
                'modified' => false,
                'revision' => $serverRevision,
                'events_count' => $serverEventsCount,
                'updated_at_epoch' => $serverEpoch
            ], 'No changes since timestamp');
        }

        $teams = [
            self::fetchTeamWithSquad($pdo, (string)$match['team_a_id'], (string)$match['team_a_name'], false),
            self::fetchTeamWithSquad($pdo, (string)$match['team_b_id'], (string)$match['team_b_name'], false),
        ];

        Response::success([
            'id' => $match['id'],
            'tournament_id' => $match['tournament_id'],
            'status' => $match['status'],
            'result_text' => $match['result_text'],
            'creator_id' => $match['creator_id'],
            'creator_name' => $match['creator_name'],
            'creator_code' => $match['creator_code'],
            'team_a_id' => $match['team_a_id'],
            'team_b_id' => $match['team_b_id'],
            'team_a_name' => $match['team_a_name'],
            'team_b_name' => $match['team_b_name'],
            'overs_limit' => (int)$match['overs_limit'],
            'balls_per_over' => (int)$match['balls_per_over'],
            'revision' => $serverRevision,
            'events_count' => $serverEventsCount,
            'payload' => $payload,
            'teams' => $teams,
            'modified' => true,
            'updated_at_epoch' => $serverEpoch
        ]);
    }
}
