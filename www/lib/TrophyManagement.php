<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';

/**
 * Trophies: small prizes for posting puzzles, for solving them, and for
 * solving ones on other people's sites. A trophy is
 * won the moment its count is reached and is kept for good (unpublishing a
 * puzzle later does not take it back). All SQL for user_trophies lives here.
 *
 * award() is called wherever a count can go up (a puzzle is published, an
 * answer is right, someone signs in); it gives out whatever has been earned
 * and returns the new ones so the page can celebrate them.
 */
final class TrophyManagement {

    /**
     * key => what it is. 'counts' is which number it watches: 'posted' = the
     * user's published puzzles, 'solved' = different puzzles they have answered
     * correctly (their own included), 'visited' = the ones among those that are
     * on someone else's site. Listed in the order they sit on the shelf.
     * @var array<string,array{title:string,how:string,counts:string,needs:int,icon:string}>
     */
    public const TROPHIES = [
        'posted_1'  => ['title' => 'First Puzzle',    'how' => 'Post your first puzzle',  'counts' => 'posted', 'needs' => 1,  'icon' => 'star'],
        'posted_2'  => ['title' => 'Double Trouble',  'how' => 'Post 2 puzzles',          'counts' => 'posted', 'needs' => 2,  'icon' => 'medal'],
        'posted_5'  => ['title' => 'High Five',       'how' => 'Post 5 puzzles',          'counts' => 'posted', 'needs' => 5,  'icon' => 'cup'],
        'posted_10' => ['title' => 'Puzzle Master',   'how' => 'Post 10 puzzles',         'counts' => 'posted', 'needs' => 10, 'icon' => 'crown'],
        'solved_1'  => ['title' => 'Solver',          'how' => 'Solve your first puzzle', 'counts' => 'solved', 'needs' => 1,  'icon' => 'star'],
        'solved_5'  => ['title' => 'Sharp Thinker',   'how' => 'Solve 5 puzzles',         'counts' => 'solved', 'needs' => 5,  'icon' => 'medal'],
        'solved_10' => ['title' => 'Brainiac',        'how' => 'Solve 10 puzzles',        'counts' => 'solved', 'needs' => 10, 'icon' => 'cup'],
        'solved_25' => ['title' => 'Unstoppable',     'how' => 'Solve 25 puzzles',        'counts' => 'solved', 'needs' => 25, 'icon' => 'crown'],
        'visited_1' => ['title' => 'Explorer',        'how' => "Solve someone else's puzzle",   'counts' => 'visited', 'needs' => 1, 'icon' => 'rosette'],
        'visited_5' => ['title' => 'Globetrotter',    'how' => "Solve 5 of other people's puzzles", 'counts' => 'visited', 'needs' => 5, 'icon' => 'rosette'],
    ];

    /** Session key holding trophies won since the last page that showed them. */
    private const FLASH = 'new_trophies';

    private static function pdo(): PDO {
        return pdo();
    }

    // ---- lookups --------------------------------------------------------------

    /** The numbers trophies watch for one user. @return array{posted:int,solved:int,visited:int} */
    public static function countsFor(int $userId): array {
        $st = self::pdo()->prepare(
            'SELECT (SELECT COUNT(*) FROM puzzles WHERE user_id = ? AND is_published = 1) AS posted,
                    (SELECT COUNT(DISTINCT puzzle_id) FROM puzzle_answers WHERE user_id = ? AND is_correct = 1) AS solved,
                    (SELECT COUNT(DISTINCT a.puzzle_id) FROM puzzle_answers a JOIN puzzles p ON p.id = a.puzzle_id
                      WHERE a.user_id = ? AND a.is_correct = 1 AND p.user_id <> a.user_id) AS visited'
        );
        $st->execute([$userId, $userId, $userId]);
        $row = $st->fetch() ?: ['posted' => 0, 'solved' => 0, 'visited' => 0];
        return ['posted' => (int)$row['posted'], 'solved' => (int)$row['solved'], 'visited' => (int)$row['visited']];
    }

    /** Keys of the trophies a user has won, as key => awarded_at. */
    public static function wonBy(int $userId): array {
        $st = self::pdo()->prepare('SELECT trophy_key, awarded_at FROM user_trophies WHERE user_id = ?');
        $st->execute([$userId]);
        return array_column($st->fetchAll(), 'awarded_at', 'trophy_key');
    }

    /** How many trophies each of several users has won: user_id => count. */
    public static function countsWonByUsers(array $userIds): array {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }
        $st = self::pdo()->prepare(
            'SELECT user_id, COUNT(*) AS n FROM user_trophies WHERE user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ') GROUP BY user_id'
        );
        $st->execute($userIds);
        return array_map('intval', array_column($st->fetchAll(), 'n', 'user_id'));
    }

    /**
     * The whole shelf for one user, won or not, in TROPHIES order.
     * @return array<int,array{key:string,title:string,how:string,icon:string,won:bool,progress:int,needs:int}>
     */
    public static function shelfFor(int $userId): array {
        $won = self::wonBy($userId);
        $counts = self::countsFor($userId);
        $shelf = [];
        foreach (self::TROPHIES as $key => $t) {
            $shelf[] = [
                'key' => $key, 'title' => $t['title'], 'how' => $t['how'], 'icon' => $t['icon'],
                'won' => isset($won[$key]),
                'progress' => min($counts[$t['counts']], $t['needs']),
                'needs' => $t['needs'],
            ];
        }
        return $shelf;
    }

    // ---- writes ---------------------------------------------------------------

    /**
     * Give $userId every trophy their counts have reached and they do not have
     * yet. Returns the newly won ones (as shelfFor() rows would describe them:
     * key, title, how, icon). Safe to call as often as you like.
     *
     * $ctx is whoever caused it (the owner publishing, an admin publishing for
     * them, the solver); it is only recorded in the activity log.
     */
    public static function award(?UserContext $ctx, int $userId): array {
        $counts = self::countsFor($userId);
        $won = self::wonBy($userId);
        $new = [];
        foreach (self::TROPHIES as $key => $t) {
            if (isset($won[$key]) || $counts[$t['counts']] < $t['needs']) {
                continue;
            }
            $st = self::pdo()->prepare('INSERT IGNORE INTO user_trophies (user_id, trophy_key) VALUES (?, ?)');
            $st->execute([$userId, $key]);
            if ($st->rowCount() === 1) {       // 0 = another request got there first
                $new[] = ['key' => $key, 'title' => $t['title'], 'how' => $t['how'], 'icon' => $t['icon']];
                try {
                    ActivityLog::log($ctx, 'trophy.award', ['user_id' => $userId, 'trophy' => $key]);
                } catch (\Throwable $e) {
                    // Best-effort logging; never disrupt the main flow.
                }
            }
        }
        return $new;
    }

    /**
     * Work everyone's trophies out again from what is true now: a trophy whose
     * count is no longer reached (because puzzles were deleted) is taken away,
     * and the ones still earned are kept with their original dates. Nothing is
     * celebrated. Admins only; used after a clean-up (admin/cleanup.php).
     * Returns how many trophies were taken away.
     */
    public static function recalculateAll(?UserContext $ctx): int {
        if (!$ctx || !$ctx->admin) {
            throw new RuntimeException('Admins only');
        }
        $removed = 0;
        $userIds = self::pdo()->query('SELECT DISTINCT user_id FROM user_trophies')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($userIds as $userId) {
            $counts = self::countsFor((int)$userId);
            foreach (array_keys(self::wonBy((int)$userId)) as $key) {
                $t = self::TROPHIES[$key] ?? null;
                if ($t !== null && $counts[$t['counts']] >= $t['needs']) {
                    continue;
                }
                $st = self::pdo()->prepare('DELETE FROM user_trophies WHERE user_id = ? AND trophy_key = ?');
                $st->execute([(int)$userId, $key]);
                $removed++;
            }
        }
        try {
            ActivityLog::log($ctx, 'trophy.recalculate', ['removed' => $removed]);
        } catch (\Throwable $e) {
            // Best-effort logging; never disrupt the main flow.
        }
        return $removed;
    }

    /**
     * award(), and when the trophies went to the person at the keyboard,
     * remember them so the next page they see can celebrate (takeFlash()).
     */
    public static function awardAndRemember(?UserContext $ctx, int $userId): array {
        $new = self::award($ctx, $userId);
        if ($new !== [] && $ctx !== null && $ctx->id === $userId && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::FLASH] = array_merge($_SESSION[self::FLASH] ?? [], $new);
        }
        return $new;
    }

    /** The trophies waiting to be celebrated; each is handed out once. */
    public static function takeFlash(): array {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION[self::FLASH])) {
            return [];
        }
        $new = (array)$_SESSION[self::FLASH];
        unset($_SESSION[self::FLASH]);
        return $new;
    }
}
