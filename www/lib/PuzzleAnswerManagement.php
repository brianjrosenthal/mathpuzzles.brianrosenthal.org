<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/AnswerChecker.php';
require_once __DIR__ . '/ContentAccess.php';
require_once __DIR__ . '/PuzzleManagement.php';
require_once __DIR__ . '/SiteManagement.php';
require_once __DIR__ . '/TrophyManagement.php';

/**
 * Readers' answers to puzzles: checking what was typed against the puzzle's
 * stored answer, remembering who has solved what. All SQL for puzzle_answers
 * lives here. The stored answer never leaves the server through this class.
 */
final class PuzzleAnswerManagement {

    private static function pdo(): PDO {
        return pdo();
    }

    // ---- lookups --------------------------------------------------------------

    public static function hasSolved(int $userId, int $puzzleId): bool {
        $st = self::pdo()->prepare('SELECT 1 FROM puzzle_answers WHERE user_id = ? AND puzzle_id = ? AND is_correct = 1 LIMIT 1');
        $st->execute([$userId, $puzzleId]);
        return $st->fetchColumn() !== false;
    }

    /** Ids of the puzzles a user has solved, as id => true (for ticking them in lists). */
    public static function solvedPuzzleIds(int $userId): array {
        $st = self::pdo()->prepare('SELECT DISTINCT puzzle_id FROM puzzle_answers WHERE user_id = ? AND is_correct = 1');
        $st->execute([$userId]);
        return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** How many different people have solved a puzzle. */
    public static function solverCount(int $puzzleId): int {
        $st = self::pdo()->prepare('SELECT COUNT(DISTINCT user_id) FROM puzzle_answers WHERE puzzle_id = ? AND is_correct = 1');
        $st->execute([$puzzleId]);
        return (int)$st->fetchColumn();
    }

    /** Longest explanation a reader may add, in characters. */
    public const MAX_EXPLANATION = 1000;

    /**
     * How the people who solved a puzzle say they worked it out: each solver's
     * most recent explanation given with a right answer, newest first.
     * @return array<int,array{user_id:int,first_name:string,avatar:string,explanation:string,created_at:string}>
     */
    public static function explanationsFor(int $puzzleId): array {
        $st = self::pdo()->prepare(
            "SELECT a.user_id, u.first_name, u.avatar, a.explanation, a.created_at
             FROM puzzle_answers a JOIN users u ON u.id = a.user_id
             WHERE a.puzzle_id = ? AND a.is_correct = 1 AND a.explanation IS NOT NULL AND a.explanation <> ''
               AND a.id = (SELECT MAX(b.id) FROM puzzle_answers b
                           WHERE b.puzzle_id = a.puzzle_id AND b.user_id = a.user_id AND b.is_correct = 1
                             AND b.explanation IS NOT NULL AND b.explanation <> '')
             ORDER BY a.id DESC"
        );
        $st->execute([$puzzleId]);
        return $st->fetchAll();
    }

    /** True when a puzzle has an answer readers can be checked against. */
    public static function canBeAnswered(array $puzzle): bool {
        return AnswerChecker::isUsable((string)($puzzle['answer'] ?? ''));
    }

    // ---- writes ---------------------------------------------------------------

    /**
     * Check and record an answer from the signed-in user. $explanation is
     * optional: how they worked it out, in their own words. It is kept with
     * the answer but plays no part in whether the answer is right.
     *
     * @return array{correct:bool,first_time:bool,trophies:array} first_time is
     *         true when this is the first right answer this user has given to
     *         this puzzle; trophies are the ones it won them.
     * @throws InvalidArgumentException with a message fit to show the reader
     */
    public static function submit(?UserContext $ctx, int $puzzleId, string $text, string $explanation = ''): array {
        if (!$ctx) {
            throw new RuntimeException('Login required');
        }
        $puzzle = PuzzleManagement::findById($puzzleId);
        // A draft can be tried by the people who can see it: its owner and admins.
        if ($puzzle === null || (empty($puzzle['is_published']) && !ContentAccess::canEdit($ctx, (int)$puzzle['user_id']))) {
            throw new InvalidArgumentException('That puzzle does not exist.');
        }
        $site = SiteManagement::findByUserId((int)$puzzle['user_id']);
        if ($site !== null && empty($site['is_public']) && !ContentAccess::canEdit($ctx, (int)$puzzle['user_id'])) {
            throw new InvalidArgumentException('That puzzle does not exist.');
        }
        if (!self::canBeAnswered($puzzle)) {
            throw new InvalidArgumentException('This puzzle has no answer to check yet.');
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            throw new InvalidArgumentException('Type your answer first.');
        }
        if (mb_strlen($text) > AnswerChecker::MAX_LENGTH) {
            throw new InvalidArgumentException('That answer is too long. Just the answer, please.');
        }

        $explanation = trim(str_replace(["\r\n", "\r"], "\n", $explanation));
        if (mb_strlen($explanation) > self::MAX_EXPLANATION) {
            throw new InvalidArgumentException('That explanation is too long. Keep it under ' . self::MAX_EXPLANATION . ' characters.');
        }

        $correct = AnswerChecker::isCorrect($text, (string)$puzzle['answer']);
        $firstTime = $correct && !self::hasSolved($ctx->id, $puzzleId);

        $st = self::pdo()->prepare('INSERT INTO puzzle_answers (puzzle_id, user_id, answer_text, explanation, is_correct) VALUES (?, ?, ?, ?, ?)');
        $st->execute([$puzzleId, $ctx->id, $text, $explanation !== '' ? $explanation : null, $correct ? 1 : 0]);
        try {
            ActivityLog::log($ctx, $correct ? 'puzzle.answer_right' : 'puzzle.answer_wrong', ['puzzle_id' => $puzzleId, 'answer' => $text]);
        } catch (\Throwable $e) {
            // Best-effort logging; never disrupt the main flow.
        }

        // The page that sent the answer celebrates these itself, so they are
        // not also kept for the next page (award, not awardAndRemember).
        $trophies = $firstTime ? TrophyManagement::award($ctx, $ctx->id) : [];
        return ['correct' => $correct, 'first_time' => $firstTime, 'trophies' => $trophies];
    }
}
