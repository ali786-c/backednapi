<?php
// 60Score / STUMPS Backend - TournamentController
// Manages tournaments, public search, publishing, and standings.

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

class TournamentController {

    public static function listPublic(): void {
        self::purgeOrphanMatches();
        $pdo = Database::getConnection();
        $q = trim($_GET['q'] ?? '');
        $limit = min(50, max(5, (int)($_GET['limit'] ?? 20)));

        if (!empty($q)) {
            $stmt = $pdo->prepare("SELECT id, name, owner_uid, venue, format, status, is_published, tournament_payload, updated_at 
                FROM tournaments 
                WHERE is_published = 1 AND (name LIKE ? OR venue LIKE ? OR id LIKE ?)
                ORDER BY updated_at DESC LIMIT ?");
            $stmt->execute(['%' . $q . '%', '%' . $q . '%', '%' . $q . '%', $limit]);
        } else {
            $stmt = $pdo->prepare("SELECT id, name, owner_uid, venue, format, status, is_published, tournament_payload, updated_at 
                FROM tournaments 
                WHERE is_published = 1
                ORDER BY updated_at DESC LIMIT ?");
            $stmt->execute([$limit]);
        }

        $results = [];
        foreach ($stmt->fetchAll() as $row) {
            $payload = json_decode($row['tournament_payload'] ?? '{}', true);
            $results[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'owner_uid' => $row['owner_uid'],
                'venue' => $row['venue'],
                'format' => $row['format'],
                'status' => $row['status'],
                'is_published' => (bool)$row['is_published'],
                'payload' => is_array($payload) ? $payload : [],
                'updated_at' => $row['updated_at']
            ];
        }

        Response::success($results);
    }

    public static function getDetail(string $id): void {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM tournaments WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $tournament = $stmt->fetch();

        if (!$tournament) {
            Response::notFound('Tournament not found');
        }

        if (empty($tournament['is_published'])) {
            $authUser = AuthMiddleware::authenticate(false);
            if (!$authUser || ($authUser['uid'] !== $tournament['owner_uid'] && ($authUser['role'] ?? '') !== 'admin')) {
                Response::forbidden('This tournament is private.');
            }
        }

        $payload = json_decode($tournament['tournament_payload'] ?? '{}', true) ?: [];

        // Fetch matches belonging to this tournament
        $stmtM = $pdo->prepare("SELECT id, match_title, stage, overs_limit, status, match_payload, updated_at FROM matches WHERE tournament_id = ? ORDER BY updated_at DESC");
        $stmtM->execute([$id]);
        $matchesOut = [];
        $teamIds = [];

        if (is_array($payload['teamIds'] ?? null)) {
            foreach ($payload['teamIds'] as $tid) {
                if (is_string($tid) && $tid !== '') {
                    $teamIds[$tid] = true;
                }
            }
        }
        if (is_array($payload['groups'] ?? null)) {
            foreach ($payload['groups'] as $g) {
                if (is_array($g['teamIds'] ?? null)) {
                    foreach ($g['teamIds'] as $tid) {
                        if (is_string($tid) && $tid !== '') {
                            $teamIds[$tid] = true;
                        }
                    }
                }
            }
        }

        foreach ($stmtM->fetchAll() as $mRow) {
            $mPayload = json_decode($mRow['match_payload'] ?? '{}', true) ?: [];
            if (!empty($mPayload['teamAId']) && is_string($mPayload['teamAId'])) {
                $teamIds[$mPayload['teamAId']] = true;
            }
            if (!empty($mPayload['teamBId']) && is_string($mPayload['teamBId'])) {
                $teamIds[$mPayload['teamBId']] = true;
            }
            $matchesOut[] = [
                'id' => $mRow['id'],
                'match_title' => $mRow['match_title'],
                'stage' => $mRow['stage'],
                'overs_limit' => (int)$mRow['overs_limit'],
                'status' => $mRow['status'],
                'payload' => $mPayload,
                'updated_at' => $mRow['updated_at'],
            ];
        }

        // Fetch referenced teams
        $teamsOut = [];
        $teamIdList = array_keys($teamIds);
        if (!empty($teamIdList)) {
            $ph = implode(',', array_fill(0, count($teamIdList), '?'));
            $stmtT = $pdo->prepare("SELECT id, name, short_name, logo_base64, team_payload, updated_at FROM teams WHERE id IN ($ph)");
            $stmtT->execute($teamIdList);
            foreach ($stmtT->fetchAll() as $tRow) {
                $teamsOut[] = [
                    'id' => $tRow['id'],
                    'name' => $tRow['name'],
                    'short_name' => $tRow['short_name'],
                    'logo_base64' => $tRow['logo_base64'],
                    'payload' => json_decode($tRow['team_payload'] ?? '{}', true) ?: [],
                    'updated_at' => $tRow['updated_at'],
                ];
            }
        }

        Response::success([
            'id' => $tournament['id'],
            'name' => $tournament['name'],
            'owner_uid' => $tournament['owner_uid'],
            'venue' => $tournament['venue'],
            'format' => $tournament['format'],
            'status' => $tournament['status'],
            'is_published' => (bool)$tournament['is_published'],
            'logo_base64' => $tournament['logo_base64'],
            'payload' => $payload,
            'matches' => $matchesOut,
            'teams' => $teamsOut,
            'updated_at' => $tournament['updated_at']
        ]);
    }

    public static function publish(array $input): void {
        $user = AuthMiddleware::authenticate(true);
        $id = trim($input['id'] ?? '');
        $isPublished = !empty($input['is_published']) ? 1 : 0;

        if (empty($id)) {
            Response::error('Tournament ID required', 422);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT owner_uid, tournament_payload FROM tournaments WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $t = $stmt->fetch();

        if (!$t) {
            Response::notFound('Tournament not found');
        }

        if ($t['owner_uid'] !== $user['uid'] && ($user['role'] ?? '') !== 'admin') {
            Response::forbidden('Only the tournament owner can publish or unpublish.');
        }

        $payload = json_decode($t['tournament_payload'] ?? '{}', true);
        if (is_array($payload)) {
            $payload['published'] = (bool)$isPublished;
            $nowEpoch = (int)round(microtime(true) * 1000);
            $payload['updatedAtEpoch'] = $nowEpoch;
            $update = $pdo->prepare("UPDATE tournaments SET is_published = ?, tournament_payload = ?, updated_at_epoch = GREATEST(updated_at_epoch, ?) WHERE id = ?");
            $update->execute([$isPublished, json_encode($payload, JSON_UNESCAPED_UNICODE), $nowEpoch, $id]);
        } else {
            $update = $pdo->prepare("UPDATE tournaments SET is_published = ? WHERE id = ?");
            $update->execute([$isPublished, $id]);
        }

        Response::success(['id' => $id, 'is_published' => (bool)$isPublished], 'Publishing status updated');
    }

    /**
     * Permanent Cascade Deletion: Deletes tournament AND all related matches + generates tombstones.
     */
    public static function delete(string $id): void {
        $user = AuthMiddleware::authenticate(true);
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("SELECT id, owner_uid, name FROM tournaments WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $tournament = $stmt->fetch();

        if (!$tournament) {
            Response::notFound('Tournament not found');
        }

        if ($tournament['owner_uid'] !== $user['uid'] && $user['role'] !== 'admin') {
            Response::forbidden('Only the tournament owner can delete this tournament.');
        }

        $pdo->beginTransaction();
        try {
            // 1. Fetch all match IDs belonging to this tournament
            $stmtMatches = $pdo->prepare("SELECT id FROM matches WHERE tournament_id = ?");
            $stmtMatches->execute([$id]);
            $matchIds = $stmtMatches->fetchAll(PDO::FETCH_COLUMN);

            $nowEpoch = (int)round(microtime(true) * 1000);

            // 2. Insert deletion tombstones for each match so client sync drops them
            $stmtTomb = $pdo->prepare("INSERT INTO tombstones (doc_id, entity_kind, entity_id, owner_uid, deleted_at_epoch, device_id)
                VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE deleted_at_epoch = GREATEST(deleted_at_epoch, VALUES(deleted_at_epoch))");

            foreach ($matchIds as $mid) {
                $docId = $user['uid'] . '|match__' . $mid;
                $stmtTomb->execute([$docId, 'match', $mid, $user['uid'], $nowEpoch, 'cascade_tournament']);
            }

            // 3. Cascade delete matches from matches table
            $delMatches = $pdo->prepare("DELETE FROM matches WHERE tournament_id = ?");
            $delMatches->execute([$id]);
            $deletedMatchesCount = $delMatches->rowCount();

            // 3b. Cascade delete drafts and insert draft tombstones
            $stmtD = $pdo->prepare("SELECT id, owner_uid FROM drafts WHERE tournament_id = ?");
            $stmtD->execute([$id]);
            foreach ($stmtD->fetchAll() as $dRow) {
                $dOwner = $dRow['owner_uid'] ?? $user['uid'];
                $docIdD = $dOwner . '|draft__' . $dRow['id'];
                $stmtTomb->execute([$docIdD, 'draft', $dRow['id'], $dOwner, $nowEpoch, 'server']);
            }
            $pdo->prepare("DELETE FROM drafts WHERE tournament_id = ?")->execute([$id]);

            // 4. Insert tournament tombstone
            $docIdT = $user['uid'] . '|tournament__' . $id;
            $stmtTomb->execute([$docIdT, 'tournament', $id, $user['uid'], $nowEpoch, 'server']);

            // 5. Delete tournament from tournaments table
            $delT = $pdo->prepare("DELETE FROM tournaments WHERE id = ?");
            $delT->execute([$id]);

            $pdo->commit();

            Response::success([
                'id' => $id,
                'deleted_matches_count' => $deletedMatchesCount,
                'deleted_match_ids' => $matchIds
            ], 'Tournament and all related matches deleted successfully');

        } catch (Exception $e) {
            $pdo->rollBack();
            Response::error('Failed to delete tournament: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Purges any orphan matches in MySQL whose parent tournament was deleted
     */
    public static function purgeOrphanMatches(): int {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("DELETE FROM matches WHERE tournament_id IS NOT NULL AND tournament_id != '' AND tournament_id NOT IN (SELECT id FROM tournaments)");
        $stmt->execute();
        return $stmt->rowCount();
    }
}
