<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/UserManagement.php';
require_once __DIR__ . '/LeaderboardManagement.php';

/**
 * Teams: groups of people an admin makes up, for the team leaderboard. A
 * person is in at most one team. A team's points are the sum of its members'
 * points on the individual leaderboard (LeaderboardManagement); nothing about
 * points is stored. All SQL for teams and team_members lives here.
 *
 * Only admins change teams. The tables arrive with migration 004; until it has
 * been applied isAvailable() is false and the rest of the site carries on
 * without teams.
 */
final class TeamManagement {

    public const MAX_NAME_CHARS = 60;

    private static function pdo(): PDO {
        return pdo();
    }

    private static function log(?UserContext $ctx, string $action, array $meta): void {
        try {
            ActivityLog::log($ctx, $action, $meta);
        } catch (\Throwable $e) {
            // Best-effort logging; never disrupt the main flow.
        }
    }

    private static function assertAdmin(?UserContext $ctx): void {
        if (!$ctx || !$ctx->admin) {
            throw new RuntimeException('Admins only');
        }
    }

    // ---- lookups --------------------------------------------------------------

    /** True when the teams tables exist (migration 004 has been applied). */
    public static function isAvailable(): bool {
        try {
            self::pdo()->query('SELECT 1 FROM teams LIMIT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** True when there is at least one team to show a board for. */
    public static function hasTeams(): bool {
        try {
            return (int)self::pdo()->query('SELECT COUNT(*) FROM teams')->fetchColumn() > 0;
        } catch (\Throwable $e) {
            return false;                  // the tables are not there yet
        }
    }

    public static function findById(int $id): ?array {
        $st = self::pdo()->prepare('SELECT * FROM teams WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Every team by name, with how many people are in it. */
    public static function listTeams(): array {
        return self::pdo()->query(
            'SELECT t.*, (SELECT COUNT(*) FROM team_members m WHERE m.team_id = t.id) AS member_count
             FROM teams t ORDER BY t.name'
        )->fetchAll();
    }

    /** Which team each person is in: user_id => team_id. People in no team are left out. */
    public static function teamIdsByUser(): array {
        return array_map('intval', array_column(
            self::pdo()->query('SELECT user_id, team_id FROM team_members')->fetchAll(), 'team_id', 'user_id'));
    }

    /** Which team each person is in, by name: user_id => team name. For labelling the individual board. */
    public static function teamNamesByUser(): array {
        try {
            return array_column(self::pdo()->query(
                'SELECT m.user_id, t.name FROM team_members m JOIN teams t ON t.id = m.team_id'
            )->fetchAll(), 'name', 'user_id');
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The team leaderboard: every team, best first, with its members and what
     * each brings. A team's points are the sum of its members' points on the
     * individual board; ties share a rank. A member who is not on the
     * individual board (no public site) is listed with 0.
     *
     * @return array<int,array{rank:int,id:int,name:string,points:int,solved:int,
     *                         members:array<int,array{user_id:int,first_name:string,avatar:string,points:int,solved:int}>}>
     */
    public static function standings(): array {
        $individual = array_column(LeaderboardManagement::standings(), null, 'user_id');
        $teams = [];
        foreach (self::listTeams() as $t) {
            $teams[(int)$t['id']] = ['id' => (int)$t['id'], 'name' => (string)$t['name'], 'points' => 0, 'solved' => 0, 'members' => []];
        }
        $members = self::pdo()->query(
            'SELECT m.team_id, u.id AS user_id, u.first_name, u.avatar
             FROM team_members m JOIN users u ON u.id = m.user_id ORDER BY u.first_name, u.id'
        )->fetchAll();
        foreach ($members as $m) {
            $teamId = (int)$m['team_id'];
            if (!isset($teams[$teamId])) {
                continue;
            }
            $row = $individual[(int)$m['user_id']] ?? null;
            $member = [
                'user_id' => (int)$m['user_id'], 'first_name' => (string)$m['first_name'], 'avatar' => (string)$m['avatar'],
                'points' => (int)($row['points'] ?? 0), 'solved' => (int)($row['solved'] ?? 0),
            ];
            $teams[$teamId]['members'][] = $member;
            $teams[$teamId]['points'] += $member['points'];
            $teams[$teamId]['solved'] += $member['solved'];
        }
        $teams = array_values($teams);
        foreach ($teams as &$team) {
            usort($team['members'], static fn(array $a, array $b): int => [$b['points'], $a['first_name']] <=> [$a['points'], $b['first_name']]);
        }
        unset($team);
        usort($teams, static fn(array $a, array $b): int => [$b['points'], $a['name']] <=> [$a['points'], $b['name']]);

        $rank = 0;
        $previous = null;
        foreach ($teams as $i => &$team) {
            if ($team['points'] !== $previous) {
                $rank = $i + 1;
                $previous = $team['points'];
            }
            $team['rank'] = $rank;
        }
        unset($team);
        return $teams;
    }

    // ---- writes (admins only) ---------------------------------------------------

    private static function cleanName(string $name, ?int $exceptId): string {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            throw new InvalidArgumentException('Give the team a name.');
        }
        if (mb_strlen($name) > self::MAX_NAME_CHARS) {
            throw new InvalidArgumentException('A team name can be ' . self::MAX_NAME_CHARS . ' characters at most.');
        }
        $st = self::pdo()->prepare('SELECT id FROM teams WHERE name = ? AND (? IS NULL OR id <> ?) LIMIT 1');
        $st->execute([$name, $exceptId, $exceptId]);
        if ($st->fetchColumn() !== false) {
            throw new InvalidArgumentException('There is already a team called "' . $name . '".');
        }
        return $name;
    }

    public static function create(?UserContext $ctx, string $name): int {
        self::assertAdmin($ctx);
        $name = self::cleanName($name, null);
        $st = self::pdo()->prepare('INSERT INTO teams (name) VALUES (?)');
        $st->execute([$name]);
        $id = (int)self::pdo()->lastInsertId();
        self::log($ctx, 'team.create', ['team_id' => $id, 'name' => $name]);
        return $id;
    }

    public static function rename(?UserContext $ctx, int $id, string $name): void {
        self::assertAdmin($ctx);
        if (!self::findById($id)) {
            throw new RuntimeException('Team not found.');
        }
        $name = self::cleanName($name, $id);
        $st = self::pdo()->prepare('UPDATE teams SET name = ? WHERE id = ?');
        $st->execute([$name, $id]);
        self::log($ctx, 'team.rename', ['team_id' => $id, 'name' => $name]);
    }

    /** Delete a team. Its members stay; they are simply in no team afterwards. */
    public static function delete(?UserContext $ctx, int $id): void {
        self::assertAdmin($ctx);
        $team = self::findById($id);
        if (!$team) {
            throw new RuntimeException('Team not found.');
        }
        $st = self::pdo()->prepare('DELETE FROM teams WHERE id = ?');     // team_members follow by foreign key
        $st->execute([$id]);
        self::log($ctx, 'team.delete', ['team_id' => $id, 'name' => $team['name']]);
    }

    /** Put a person in a team, moving them out of any other; null takes them out of their team. */
    public static function setTeamForUser(?UserContext $ctx, int $userId, ?int $teamId): void {
        self::assertAdmin($ctx);
        if (!UserManagement::findById($userId)) {
            throw new RuntimeException('User not found.');
        }
        if ($teamId === null) {
            $st = self::pdo()->prepare('DELETE FROM team_members WHERE user_id = ?');
            $st->execute([$userId]);
        } else {
            if (!self::findById($teamId)) {
                throw new RuntimeException('Team not found.');
            }
            $st = self::pdo()->prepare(
                'INSERT INTO team_members (user_id, team_id) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE joined_at = IF(team_id = VALUES(team_id), joined_at, NOW()), team_id = VALUES(team_id)'
            );
            $st->execute([$userId, $teamId]);
        }
        self::log($ctx, 'team.assign', ['user_id' => $userId, 'team_id' => $teamId]);
    }

    /**
     * Set everyone's team at once (the grid on Admin -> Teams): user_id =>
     * team_id, with 0 or '' meaning no team. Only people whose team actually
     * changes are touched. Returns how many changed.
     */
    public static function assignMany(?UserContext $ctx, array $teamByUser): int {
        self::assertAdmin($ctx);
        $current = self::teamIdsByUser();
        $changed = 0;
        foreach ($teamByUser as $userId => $teamId) {
            $userId = (int)$userId;
            $teamId = (int)$teamId > 0 ? (int)$teamId : null;
            if (($current[$userId] ?? null) === $teamId) {
                continue;
            }
            self::setTeamForUser($ctx, $userId, $teamId);
            $changed++;
        }
        return $changed;
    }
}
