<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/ContentAccess.php';
require_once __DIR__ . '/Slugger.php';
require_once __DIR__ . '/AnswerChecker.php';
require_once __DIR__ . '/TrophyManagement.php';

/**
 * Puzzles: the posts of a child's site. Puzzles are written by Claude
 * ("Write me a puzzle", PuzzleGenerationManagement); there is no form for
 * writing one by hand. The owner can publish, unpublish and delete theirs;
 * only an admin can change what a puzzle says (update()), to repair one.
 * Each has a question and, optionally,
 * a hint, a solution and a "go further" follow-up, plus a teaser, up to three
 * topics and a 1-3 star difficulty. A puzzle with an answer can be answered
 * on the site: readers type theirs and it is checked (AnswerChecker). All SQL for the puzzles table lives here.
 */
final class PuzzleManagement {

    public const MAX_TOPICS = 3;
    public const MAX_TOPIC_CHARS = 30;
    public const MIN_DIFFICULTY = 1;
    public const MAX_DIFFICULTY = 3;

    public const DIFFICULTY_LABELS = [
        1 => 'Easy',
        2 => 'Medium',
        3 => 'Hard',
    ];
    /** What a new puzzle starts at in the editor. */
    public const DEFAULT_DIFFICULTY = 2;

    /** The Markdown parts of a puzzle after the question, in display order. */
    private const OPTIONAL_PARTS = ['hint_markdown', 'solution_markdown', 'further_markdown'];

    private static function pdo(): PDO {
        return pdo();
    }

    private static function log(string $action, array $meta): void {
        try {
            ActivityLog::log(UserContext::getLoggedInUserContext(), $action, $meta);
        } catch (\Throwable $e) {
            // Best-effort logging; never disrupt the main flow.
        }
    }

    // ---- lookups ----------------------------------------------------------

    public static function findById(int $id): ?array {
        $st = self::pdo()->prepare('SELECT * FROM puzzles WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function findBySlug(int $userId, string $slug): ?array {
        $st = self::pdo()->prepare('SELECT * FROM puzzles WHERE user_id = ? AND slug = ? LIMIT 1');
        $st->execute([$userId, $slug]);
        return $st->fetch() ?: null;
    }

    /**
     * A user's puzzles, newest first: published ones by publication time,
     * with drafts (only when asked for) on top, newest draft first.
     */
    public static function listForUser(int $userId, bool $includeDrafts): array {
        $sql = 'SELECT * FROM puzzles WHERE user_id = ?'
             . ($includeDrafts ? '' : ' AND is_published = 1')
             . ' ORDER BY is_published ASC, published_at DESC, created_at DESC, id DESC';
        $st = self::pdo()->prepare($sql);
        $st->execute([$userId]);
        return $st->fetchAll();
    }

    /**
     * The puzzles on either side of one in listForUser() order, for the
     * links at the bottom of a puzzle page.
     * @return array{newer:?array,older:?array}
     */
    public static function neighbors(array $puzzle, bool $includeDrafts): array {
        $all = self::listForUser((int)$puzzle['user_id'], $includeDrafts);
        foreach ($all as $i => $row) {
            if ((int)$row['id'] === (int)$puzzle['id']) {
                return ['newer' => $all[$i - 1] ?? null, 'older' => $all[$i + 1] ?? null];
            }
        }
        return ['newer' => null, 'older' => null];
    }

    public static function slugExists(int $userId, string $slug, ?int $exceptId = null): bool {
        $st = self::pdo()->prepare(
            'SELECT COUNT(*) FROM puzzles WHERE user_id = ? AND slug = ? AND (? IS NULL OR id <> ?)'
        );
        $st->execute([$userId, $slug, $exceptId, $exceptId]);
        return (int)$st->fetchColumn() > 0;
    }

    /** "strategy,patterns" -> ['strategy', 'patterns'] */
    public static function topicsOf(array $puzzle): array {
        $topics = array_map('trim', explode(',', (string)($puzzle['topics'] ?? '')));
        return array_values(array_filter($topics, static fn(string $t): bool => $t !== ''));
    }

    /**
     * Group puzzles under each of their topics, topics in alphabetical order.
     * A puzzle with two topics appears twice; puzzles without topics come
     * last under ''.
     * @return array<string,array<int,array>>
     */
    public static function groupByTopic(array $puzzles): array {
        $groups = [];
        $untagged = [];
        foreach ($puzzles as $p) {
            $topics = self::topicsOf($p);
            if ($topics === []) {
                $untagged[] = $p;
            }
            foreach ($topics as $t) {
                $groups[$t][] = $p;
            }
        }
        ksort($groups);
        if ($untagged !== []) {
            $groups[''] = $untagged;
        }
        return $groups;
    }

    // ---- writes -----------------------------------------------------------

    /**
     * @param array{title:string,slug?:string,teaser?:string,topics?:string|array,difficulty?:int,
     *              question_markdown:string,hint_markdown?:string,solution_markdown?:string,
     *              further_markdown?:string,answer?:string,is_published?:bool,published_at?:string} $data
     *        published_at ('Y-m-d H:i:s') is only for imports; publishing normally stamps the current time.
     */
    public static function create(?UserContext $ctx, int $userId, array $data): int {
        ContentAccess::assertCanEdit($ctx, $userId);
        $row = self::validate($userId, $data, null);
        $publish = !empty($data['is_published']);
        $publishedAt = null;
        if ($publish) {
            $publishedAt = trim((string)($data['published_at'] ?? '')) ?: date('Y-m-d H:i:s');
        }

        $st = self::pdo()->prepare(
            'INSERT INTO puzzles (user_id, slug, title, teaser, topics, difficulty,
                                  question_markdown, hint_markdown, solution_markdown, further_markdown,
                                  answer, is_published, published_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $userId, $row['slug'], $row['title'], $row['teaser'], $row['topics'], $row['difficulty'],
            $row['question_markdown'], $row['hint_markdown'], $row['solution_markdown'], $row['further_markdown'],
            $row['answer'], $publish ? 1 : 0, $publishedAt,
        ]);
        $id = (int)self::pdo()->lastInsertId();
        self::log('puzzle.create', ['puzzle_id' => $id, 'user_id' => $userId, 'title' => $row['title'], 'published' => $publish]);
        if ($publish) {
            TrophyManagement::awardAndRemember($ctx, $userId);
        }
        return $id;
    }

    /** True when $ctx may change what a puzzle says: admins only. */
    public static function canRewrite(?UserContext $ctx): bool {
        return $ctx !== null && $ctx->admin;
    }

    /**
     * Update the fields present in $data; the rest keep their values. Admins
     * only: a puzzle's words, answer and level are Claude's, and its owner
     * cannot change them (that would also let them set its points).
     */
    public static function update(?UserContext $ctx, int $id, array $data): void {
        $puzzle = self::findById($id);
        if (!$puzzle) {
            throw new RuntimeException('Puzzle not found.');
        }
        $userId = (int)$puzzle['user_id'];
        if (!$ctx) {
            throw new RuntimeException('Login required');
        }
        if (!self::canRewrite($ctx)) {
            throw new RuntimeException('Only an admin can change a puzzle.');
        }
        $row = self::validate($userId, $data + $puzzle, $id);

        $st = self::pdo()->prepare(
            'UPDATE puzzles SET slug = ?, title = ?, teaser = ?, topics = ?, difficulty = ?,
                                question_markdown = ?, hint_markdown = ?, solution_markdown = ?, further_markdown = ?,
                                answer = ?
             WHERE id = ?'
        );
        $st->execute([
            $row['slug'], $row['title'], $row['teaser'], $row['topics'], $row['difficulty'],
            $row['question_markdown'], $row['hint_markdown'], $row['solution_markdown'], $row['further_markdown'],
            $row['answer'], $id,
        ]);
        self::log('puzzle.update', ['puzzle_id' => $id, 'title' => $row['title']]);

        if (array_key_exists('is_published', $data) && (bool)$data['is_published'] !== (bool)$puzzle['is_published']) {
            self::setPublished($ctx, $id, (bool)$data['is_published']);
        }
    }

    /**
     * Publish or unpublish. The first publication stamps published_at; a
     * puzzle that is unpublished and published again keeps its original
     * place in the list.
     */
    public static function setPublished(?UserContext $ctx, int $id, bool $published): void {
        $puzzle = self::findById($id);
        if (!$puzzle) {
            throw new RuntimeException('Puzzle not found.');
        }
        ContentAccess::assertCanEdit($ctx, (int)$puzzle['user_id']);

        $st = self::pdo()->prepare(
            'UPDATE puzzles SET is_published = ?, published_at = CASE WHEN ? = 1 THEN COALESCE(published_at, ?) ELSE published_at END
             WHERE id = ?'
        );
        $st->execute([$published ? 1 : 0, $published ? 1 : 0, date('Y-m-d H:i:s'), $id]);
        self::log($published ? 'puzzle.publish' : 'puzzle.unpublish', ['puzzle_id' => $id, 'title' => $puzzle['title']]);
        if ($published) {
            TrophyManagement::awardAndRemember($ctx, (int)$puzzle['user_id']);
        }
    }

    /**
     * Every puzzle that is not as Claude wrote it, on every site:
     *   - 'written by hand': it did not come from "Write me a puzzle" (no
     *     puzzle_generations row points at it);
     *   - 'edited by hand': Claude wrote it, and someone changed it afterwards
     *     in the editor (the activity log has a 'puzzle.update' for it). The
     *     log does not say which part was changed, so any edit counts: the
     *     hint, the answer, the level or the wording.
     * For the clean-up on admin/cleanup.php. Newest first within each owner.
     *
     * @return array<int,array{id:int,user_id:int,first_name:string,title:string,slug:string,is_published:int,why:string}>
     */
    public static function listNotAsWritten(): array {
        $edited = array_fill_keys(ActivityLog::metadataIdsFor('puzzle.update', 'puzzle_id'), true);
        $rows = self::pdo()->query(
            'SELECT p.id, p.user_id, u.first_name, p.title, p.slug, p.is_published,
                    (SELECT COUNT(*) FROM puzzle_generations g WHERE g.puzzle_id = p.id) AS written_by_claude
             FROM puzzles p JOIN users u ON u.id = p.user_id
             ORDER BY u.first_name, u.id, p.id DESC'
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $why = (int)$row['written_by_claude'] === 0 ? 'written by hand' : (isset($edited[(int)$row['id']]) ? 'edited by hand' : null);
            if ($why !== null) {
                unset($row['written_by_claude']);
                $out[] = ['id' => (int)$row['id'], 'user_id' => (int)$row['user_id'], 'is_published' => (int)$row['is_published'], 'why' => $why] + $row;
            }
        }
        return $out;
    }

    /**
     * Delete the puzzles listNotAsWritten() names, with the answers people gave
     * to them (by foreign key). Accounts, sites, teams and every other puzzle
     * are left alone. Admins only. Returns how many were deleted.
     */
    public static function deleteNotAsWritten(?UserContext $ctx): int {
        if (!$ctx || !$ctx->admin) {
            throw new RuntimeException('Admins only');
        }
        $doomed = self::listNotAsWritten();
        if ($doomed === []) {
            return 0;
        }
        $ids = array_column($doomed, 'id');
        $st = self::pdo()->prepare('DELETE FROM puzzles WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        self::log('puzzle.delete_not_as_written', ['count' => count($ids), 'puzzle_ids' => $ids, 'titles' => array_column($doomed, 'title')]);
        return count($ids);
    }

    public static function delete(?UserContext $ctx, int $id): void {
        $puzzle = self::findById($id);
        if (!$puzzle) {
            throw new RuntimeException('Puzzle not found.');
        }
        ContentAccess::assertCanEdit($ctx, (int)$puzzle['user_id']);

        $st = self::pdo()->prepare('DELETE FROM puzzles WHERE id = ?');
        $st->execute([$id]);
        self::log('puzzle.delete', ['puzzle_id' => $id, 'user_id' => (int)$puzzle['user_id'], 'title' => $puzzle['title']]);
    }

    // ---- validation -------------------------------------------------------

    /**
     * "Number Patterns, strategy,  strategy" -> ['number patterns', 'strategy'].
     * Accepts a comma-separated string or a list. Throws on a label that is
     * too long, has characters other than letters, digits, spaces and
     * hyphens, or when there are more than MAX_TOPICS.
     * @param string|array $raw
     * @return string[]
     */
    public static function normalizeTopics($raw): array {
        $parts = is_array($raw) ? $raw : explode(',', (string)$raw);
        $topics = [];
        foreach ($parts as $part) {
            $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$part) ?? ''), 'UTF-8');
            if ($t === '' || in_array($t, $topics, true)) {
                continue;
            }
            if (mb_strlen($t) > self::MAX_TOPIC_CHARS) {
                throw new InvalidArgumentException('Topic "' . $t . '" is too long (' . self::MAX_TOPIC_CHARS . ' characters at most).');
            }
            if (preg_match('/^[\p{L}\p{N}]+(?:[ -][\p{L}\p{N}]+)*$/u', $t) !== 1) {
                throw new InvalidArgumentException('Topic "' . $t . '" may only contain letters, numbers, spaces and hyphens.');
            }
            $topics[] = $t;
        }
        if (count($topics) > self::MAX_TOPICS) {
            throw new InvalidArgumentException('A puzzle can have at most ' . self::MAX_TOPICS . ' topics.');
        }
        return $topics;
    }

    /** Validated column values for a create or update. */
    private static function validate(int $userId, array $data, ?int $exceptId): array {
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('Give your puzzle a title.');
        }
        if (mb_strlen($title) > 150) {
            throw new InvalidArgumentException('Title must be 150 characters or fewer.');
        }

        $question = (string)($data['question_markdown'] ?? '');
        if (trim($question) === '') {
            throw new InvalidArgumentException('Write the puzzle itself: what should the reader figure out?');
        }

        $teaser = trim(preg_replace('/\s+/u', ' ', (string)($data['teaser'] ?? '')) ?? '');
        if (mb_strlen($teaser) > 255) {
            throw new InvalidArgumentException('The teaser must be 255 characters or fewer.');
        }

        $difficulty = (int)($data['difficulty'] ?? self::MIN_DIFFICULTY);
        if ($difficulty < self::MIN_DIFFICULTY || $difficulty > self::MAX_DIFFICULTY) {
            throw new InvalidArgumentException('Difficulty must be 1, 2 or 3 stars.');
        }

        $slug = strtolower(trim((string)($data['slug'] ?? '')));
        if ($slug === '') {
            $base = Slugger::fromText($title);
            $slug = Slugger::makeUnique($base === '' ? 'puzzle' : $base,
                static fn(string $s): bool => self::slugExists($userId, $s, $exceptId));
        }
        if (!Slugger::isValid($slug)) {
            throw new InvalidArgumentException('URL names may only contain lowercase letters, numbers and hyphens (e.g. "the-ribbon-loop").');
        }
        if (self::slugExists($userId, $slug, $exceptId)) {
            throw new InvalidArgumentException('Another of your puzzles already uses the URL name "' . $slug . '".');
        }

        $row = [
            'title' => $title,
            'slug' => $slug,
            'teaser' => $teaser,
            'topics' => implode(',', self::normalizeTopics($data['topics'] ?? '')),
            'difficulty' => $difficulty,
            'question_markdown' => $question,
        ];
        foreach (self::OPTIONAL_PARTS as $part) {
            $row[$part] = (string)($data[$part] ?? '');
        }

        // The answer readers are checked against: optional, but if given it
        // must be something that can be checked.
        $answer = trim(preg_replace('/[ \t]+/u', ' ', (string)($data['answer'] ?? '')) ?? '');
        if (mb_strlen($answer) > 255) {
            throw new InvalidArgumentException('The answer must be 255 characters or fewer. Just the answer, not how to get it.');
        }
        if ($answer !== '' && !AnswerChecker::isUsable($answer)) {
            throw new InvalidArgumentException('The answer needs a number or a word in it, such as 8 or 3/4.');
        }
        $row['answer'] = $answer;
        return $row;
    }
}
