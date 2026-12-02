<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';

/**
 * The leaderboard: everyone with a public site, ranked by points. Points are
 * worked out from what is already recorded (puzzle_answers, puzzles), so there
 * is nothing to keep in step and deleting a puzzle takes its points with it.
 *
 * One board for all the sites: a puzzle counts wherever it is, the solver's
 * own site included (most children start by solving the puzzles written for
 * their own site, and that is real work: they have not seen the answer).
 *
 *   - solving a puzzle, on any site: 10, 50 or 200 for an easy, medium or hard
 *     one, once per puzzle;
 *   - someone else solving one of your puzzles: 5 for you, once per solver
 *     per puzzle.
 *
 * An admin can zero everyone's points to start a new round (resetPoints()).
 * Nothing is deleted: the moment of the reset is remembered, and only puzzles
 * first solved after it count. Solved ticks, explanations and trophies stay.
 *
 * All SQL for the leaderboard lives here.
 */
final class LeaderboardManagement {

    /** Points for solving a puzzle, by its difficulty (1-3 stars). */
    public const SOLVE_POINTS = [1 => 10, 2 => 50, 3 => 200];
    /** Points to a puzzle's author each time someone else solves it. */
    public const AUTHOR_POINTS = 5;

    /** Settings key holding when points were last zeroed (the database's clock, 'Y-m-d H:i:s'); unset = never. */
    private const RESET_SETTING = 'points_reset_at';

    /** When points were last zeroed, as the database recorded it, or '' if they never were. */
    public static function pointsResetAt(): string {
        return Settings::get(self::RESET_SETTING, '');
    }

    /**
     * Zero everyone's points, individuals and so teams too, to start a new
     * round. Admins only. From now on only puzzles someone solves for the
     * first time count; what was solved before earns nothing again.
     */
    public static function resetPoints(?UserContext $ctx): void {
        if (!$ctx || !$ctx->admin) {
            throw new RuntimeException('Admins only');
        }
        // The database's own clock, the one puzzle_answers.created_at is stamped with.
        $now = (string)pdo()->query('SELECT NOW()')->fetchColumn();
        Settings::set(self::RESET_SETTING, $now);
        try {
            ActivityLog::log($ctx, 'leaderboard.reset_points', ['at' => $now]);
        } catch (\Throwable $e) {
            // Best-effort logging; never disrupt the main flow.
        }
    }

    /** What a puzzle is worth to someone who solves it. */
    public static function pointsFor(array $puzzle): int {
        return self::SOLVE_POINTS[(int)$puzzle['difficulty']] ?? self::SOLVE_POINTS[1];
    }

    /**
     * Everyone with a public site, best first. Ties share a rank ("1, 2, 2, 4").
     *
     * @return array<int,array{rank:int,user_id:int,first_name:string,avatar:string,slug:string,domain:?string,
     *                         site_title:string,points:int,solved:int,solved_by_others:int,trophies:int}>
     */
    public static function standings(): array {
        // One row per (solver, puzzle) solved, on any site, with when it was
        // first solved; after a reset only solves first made since then count.
        $since = self::pointsResetAt();
        $sinceSql = $since !== '' ? ' HAVING MIN(a.created_at) >= ' . pdo()->quote($since) : '';
        $solves = "(SELECT a.user_id AS solver_id, a.puzzle_id, p.user_id AS author_id, p.difficulty
                    FROM puzzle_answers a JOIN puzzles p ON p.id = a.puzzle_id
                    WHERE a.is_correct = 1
                    GROUP BY a.user_id, a.puzzle_id, p.user_id, p.difficulty$sinceSql)";
        // The same table as SOLVE_POINTS, for the database to add up.
        $worth = 'CASE difficulty';
        foreach (self::SOLVE_POINTS as $stars => $points) {
            $worth .= ' WHEN ' . (int)$stars . ' THEN ' . (int)$points;
        }
        $worth .= ' ELSE ' . (int)self::SOLVE_POINTS[1] . ' END';
        $rows = pdo()->query(
            "SELECT u.id AS user_id, u.first_name, u.avatar, s.slug, s.domain, s.title AS site_title,
                    COALESCE(sv.points, 0) + COALESCE(au.points, 0) AS points,
                    COALESCE(sv.solved, 0) AS solved,
                    COALESCE(au.solved_by_others, 0) AS solved_by_others,
                    (SELECT COUNT(*) FROM user_trophies t WHERE t.user_id = u.id) AS trophies
             FROM sites s
             JOIN users u ON u.id = s.user_id
             LEFT JOIN (SELECT solver_id, SUM($worth) AS points, COUNT(*) AS solved
                        FROM $solves x GROUP BY solver_id) sv ON sv.solver_id = u.id
             LEFT JOIN (SELECT author_id, " . self::AUTHOR_POINTS . " * COUNT(*) AS points, COUNT(*) AS solved_by_others
                        FROM $solves y WHERE solver_id <> author_id GROUP BY author_id) au ON au.author_id = u.id
             WHERE s.is_public = 1
             ORDER BY points DESC, solved DESC, u.first_name, u.id"
        )->fetchAll();

        $rank = 0;
        $previous = null;
        foreach ($rows as $i => &$row) {
            foreach (['user_id', 'points', 'solved', 'solved_by_others', 'trophies'] as $number) {
                $row[$number] = (int)$row[$number];
            }
            if ($row['points'] !== $previous) {
                $rank = $i + 1;
                $previous = $row['points'];
            }
            $row['rank'] = $rank;
        }
        unset($row);
        return $rows;
    }
}
