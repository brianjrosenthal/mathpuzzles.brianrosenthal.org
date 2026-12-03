<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/ContentAccess.php';
require_once __DIR__ . '/UserManagement.php';
require_once __DIR__ . '/SiteManagement.php';
require_once __DIR__ . '/PuzzleManagement.php';
require_once __DIR__ . '/SiteResolver.php';

/**
 * The "Write me a puzzle" button: asks Claude for a puzzle and publishes it on
 * the child's site. The puzzle has no hint and no solution: readers work the
 * answer out and type it in to be checked. All SQL for puzzle_generations lives here.
 *
 * Writing a puzzle takes a minute or two, longer than a web request should
 * last, so it runs as a background job:
 *
 *   start()    records the job, writes a briefing file and launches
 *              lib/puzzlegen/generate_puzzle.py, which calls Claude;
 *   refresh()  is polled by the waiting page; once the script has written its
 *              result file the puzzle is published on the site (or the job
 *              is marked failed) and the files are removed.
 *
 * The Python script never touches the database. Job files live in
 * PUZZLEGEN_WORK_DIR (default logs/puzzlegen/, which the web server refuses to
 * serve). Configuration is in config.local.php: ANTHROPIC_API_KEY (the script
 * then calls the Claude API) or, without a key, CLAUDE_BIN (it runs the Claude
 * CLI instead); with neither the feature is off. Also PYTHON_BIN,
 * PUZZLEGEN_MODEL, PUZZLEGEN_ENV and PUZZLEGEN_DAILY_LIMIT.
 */
final class PuzzleGenerationManagement {

    public const STATUS_RUNNING = 'running';
    public const STATUS_IMPORTING = 'importing';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    public const MAX_FOCUS_CHARS = 200;
    public const DEFAULT_DAILY_LIMIT = 30;

    /** The three levels a puzzle can be asked for at, and the stars each gets. */
    public const LEVELS = ['easy' => 1, 'medium' => 2, 'hard' => 3];
    public const DEFAULT_LEVEL = 'medium';

    /**
     * The areas a first grader's puzzle is drawn from (the Math Kangaroo
     * contest's ground for that grade), in the same shape as TOPICS and
     * described under the same names in lib/puzzlegen/grade-1.md. A first
     * grader is not asked to choose: one is picked for them.
     * @var array<string,array{label:string,tag:string}>
     */
    public const GRADE_1_TOPICS = [
        'counting'    => ['label' => 'Counting',               'tag' => 'counting'],
        'adding'      => ['label' => 'Adding and taking away', 'tag' => 'adding'],
        'stories'     => ['label' => 'Story problems',         'tag' => 'story problems'],
        'place-value' => ['label' => 'Tens and ones',          'tag' => 'tens and ones'],
        'patterns'    => ['label' => 'Patterns',               'tag' => 'patterns'],
        'number-puzzles' => ['label' => 'Number puzzles',      'tag' => 'number puzzles'],
        'balance'     => ['label' => 'Balance scales',         'tag' => 'balance scales'],
        'shapes'      => ['label' => 'Shapes',                 'tag' => 'shapes'],
        'grids'       => ['label' => 'Grids and paths',        'tag' => 'grids'],
        'dice'        => ['label' => 'Dice and cubes',         'tag' => 'cubes'],
        'ordering'    => ['label' => 'Ordering',               'tag' => 'ordering'],
        'logic'       => ['label' => 'Logic',                  'tag' => 'logic'],
        'ways'        => ['label' => 'Counting the ways',      'tag' => 'counting the ways'],
        'measuring'   => ['label' => 'Length and weight',      'tag' => 'measuring'],
        'time'        => ['label' => 'Time and calendar',      'tag' => 'time'],
        'money'       => ['label' => 'Money',                  'tag' => 'money'],
    ];

    /**
     * The topics puzzles for a grade are drawn from: TOPICS for fourth and
     * fifth grade, GRADE_1_TOPICS for first grade, and none for any other
     * grade, where the writer chooses (lib/puzzlegen/grade-other.md).
     */
    public static function topicsForGrade(int $grade): array {
        if ($grade === 4 || $grade === 5) {
            return self::TOPICS;
        }
        return $grade === 1 ? self::GRADE_1_TOPICS : [];
    }

    /** True when someone in this grade picks the topic themselves (fourth and fifth graders). */
    public static function gradeChoosesTopic(int $grade): bool {
        return $grade === 4 || $grade === 5;
    }

    /** The grade puzzles for this user's site are written for. */
    public static function gradeForUser(int $userId): int {
        return UserManagement::gradeOf(UserManagement::findById($userId));
    }

    /**
     * What a puzzle can be asked to be about. key => 'label' (shown in the
     * picker and given to the writer; lib/puzzlegen/prompt.md describes each
     * one under the same name), 'tag' (the topic the puzzle is filed under on
     * the site) and optionally 'from', the lowest level it is offered at.
     * @var array<string,array{label:string,tag:string,from?:string}>
     */
    public const TOPICS = [
        'shortcuts'     => ['label' => 'Arithmetic shortcuts',      'tag' => 'shortcuts'],
        'divisibility'  => ['label' => 'Divisibility rules',        'tag' => 'divisibility'],
        'factors'       => ['label' => 'Factors and multiples',     'tag' => 'factors'],
        'remainders'    => ['label' => 'Remainders',                'tag' => 'remainders'],
        'fractions'     => ['label' => 'Fractions',                 'tag' => 'fractions'],
        'decimals'      => ['label' => 'Decimals',                  'tag' => 'decimals'],
        'distance'      => ['label' => 'Distance, speed and time',  'tag' => 'distance'],
        'rates'         => ['label' => 'Rates',                     'tag' => 'rates'],
        'work'          => ['label' => 'Work problems',             'tag' => 'work', 'from' => 'medium'],
        'venn'          => ['label' => 'Venn diagrams',             'tag' => 'venn diagrams'],
        'equations'     => ['label' => 'Equations',                 'tag' => 'equations'],
        'area'          => ['label' => 'Area',                      'tag' => 'area'],
        'sequences'     => ['label' => 'Arithmetic sequences',      'tag' => 'sequences'],
        'triangular'    => ['label' => 'Triangular numbers',        'tag' => 'triangular numbers'],
        'counting'      => ['label' => 'Counting',                  'tag' => 'counting'],
        'primes'        => ['label' => 'Primes',                    'tag' => 'primes'],
        'measurement'   => ['label' => 'Measurement',               'tag' => 'measurement'],
        'averages'      => ['label' => 'Mean, median and mode',     'tag' => 'averages'],
        'conversion'    => ['label' => 'Fractions to decimals',     'tag' => 'fractions to decimals'],
        'puzzles'       => ['label' => 'Puzzles',                   'tag' => 'puzzles'],
        'cryptarithms'  => ['label' => 'Cryptarithms',              'tag' => 'cryptarithms'],
    ];
    /** A job with no result after this many seconds is given up on. */
    public const STALE_AFTER_SECONDS = 600;
    /** How many times a job is started in all: once, and again if its process dies. */
    public const MAX_ATTEMPTS = 2;
    /** A job whose process is gone is left this long before being restarted, in case its result is still arriving. */
    private const DEAD_GRACE_SECONDS = 10;
    /** How many of the site's newest puzzles the briefing quotes in full. */
    private const RECENT_IN_FULL = 3;

    /** @var ?callable(array):void replaces the real launch in unit tests */
    private static $launcherForTesting = null;
    private static ?string $workDirForTesting = null;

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

    // ---- configuration ------------------------------------------------------

    private static function config(string $name, $default) {
        return defined($name) ? constant($name) : $default;
    }

    /** True when the server is set up to write puzzles: an API key, or the claude command. */
    public static function isEnabled(): bool {
        return self::$launcherForTesting !== null
            || trim((string)self::config('ANTHROPIC_API_KEY', '')) !== ''
            || trim((string)self::config('CLAUDE_BIN', '')) !== '';
    }

    public static function dailyLimit(): int {
        return max(1, (int)self::config('PUZZLEGEN_DAILY_LIMIT', self::DEFAULT_DAILY_LIMIT));
    }

    public static function workDir(): string {
        $dir = self::$workDirForTesting ?? (string)self::config('PUZZLEGEN_WORK_DIR', '');
        $dir = $dir !== '' ? $dir : __DIR__ . '/../logs/puzzlegen';
        // On the server logs/puzzlegen is a link to a directory outside the web
        // root (deploy/scarsdalemath.com.sh), so a deploy, which replaces the
        // web root, cannot pull the files out from under a running job. Use
        // the real path, which stays the same from one deploy to the next.
        $real = realpath($dir);
        return rtrim($real !== false ? $real : $dir, '/');
    }

    /** For unit tests: run $launcher($job) instead of starting Python, and keep job files in $workDir. */
    public static function setLauncherForTesting(?callable $launcher, ?string $workDir = null): void {
        self::$launcherForTesting = $launcher;
        self::$workDirForTesting = $workDir;
    }

    /**
     * A job's files: the briefing PHP writes, the result and process id the
     * script writes, its log, and a count of how many times it was started.
     * @return array{brief:string,result:string,log:string,pid:string,attempt:string}
     */
    public static function jobFiles(int $id): array {
        $base = self::workDir() . '/job-' . $id;
        return ['brief' => $base . '.brief.json', 'result' => $base . '.result.json', 'log' => $base . '.log',
                'pid' => $base . '.pid', 'attempt' => $base . '.attempt'];
    }

    /**
     * Whether a job's script is still running: 'alive', 'dead' (it said which
     * process it was and that process is gone) or 'unknown' (it has not said).
     */
    private static function processState(array $files): string {
        $pid = (int)@file_get_contents($files['pid']);
        if ($pid <= 1) {
            return 'unknown';
        }
        if (function_exists('posix_kill')) {
            if (!@posix_kill($pid, 0)) {
                return 'dead';
            }
        } elseif (!is_dir('/proc/' . $pid)) {
            return is_dir('/proc') ? 'dead' : 'unknown';
        }
        // The number may have been given to some other program since.
        $cmdline = @file_get_contents('/proc/' . $pid . '/cmdline');
        return ($cmdline !== false && $cmdline !== '' && strpos($cmdline, 'generate_puzzle') === false) ? 'dead' : 'alive';
    }

    /** The end of a job's log, for the admin's list of requests; '' when it has none (it succeeded, or is long gone). */
    public static function logTail(int $id, int $maxBytes = 6000): string {
        $path = self::jobFiles($id)['log'];
        if (!is_file($path)) {
            return '';
        }
        $text = (string)@file_get_contents($path, false, null, max(0, (int)filesize($path) - $maxBytes));
        // The log quotes what the API said; never show a key if one ever got in.
        return (string)preg_replace('/sk-ant-[A-Za-z0-9_-]+/', 'sk-ant-…', $text);
    }

    /** The most recent requests on every site, newest first, for the admin's list. */
    public static function listRecent(int $limit = 60): array {
        $st = self::pdo()->prepare(
            'SELECT g.*, u.first_name, TIMESTAMPDIFF(SECOND, g.created_at, COALESCE(g.finished_at, NOW())) AS seconds
             FROM puzzle_generations g JOIN users u ON u.id = g.user_id
             ORDER BY g.id DESC LIMIT ' . max(1, min(500, $limit))
        );
        $st->execute();
        return $st->fetchAll();
    }

    // ---- lookups --------------------------------------------------------------

    public static function findById(int $id): ?array {
        $st = self::pdo()->prepare(
            'SELECT g.*, TIMESTAMPDIFF(SECOND, g.created_at, NOW()) AS age_seconds
             FROM puzzle_generations g WHERE g.id = ? LIMIT 1'
        );
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** The job still being written for this user's site, if any. */
    public static function findRunningForUser(int $userId): ?array {
        $st = self::pdo()->prepare(
            "SELECT id FROM puzzle_generations WHERE user_id = ? AND status IN ('running', 'importing')
             ORDER BY id DESC LIMIT 1"
        );
        $st->execute([$userId]);
        $id = $st->fetchColumn();
        return $id === false ? null : self::findById((int)$id);
    }

    /** How many puzzles were asked for on this user's site in the last 24 hours. */
    public static function countRecentForUser(int $userId): int {
        $st = self::pdo()->prepare(
            'SELECT COUNT(*) FROM puzzle_generations WHERE user_id = ? AND created_at > NOW() - INTERVAL 1 DAY'
        );
        $st->execute([$userId]);
        return (int)$st->fetchColumn();
    }

    /**
     * True when a topic is one of the grade's and is offered at the level
     * (work problems start at medium).
     */
    public static function topicFitsLevel(string $topic, string $level, int $grade = UserManagement::DEFAULT_GRADE): bool {
        $topics = self::topicsForGrade($grade);
        $from = $topics[$topic]['from'] ?? 'easy';
        return isset($topics[$topic], self::LEVELS[$level]) && self::LEVELS[$level] >= self::LEVELS[$from];
    }

    /**
     * A topic for "surprise me": one of the user's grade's that fits the
     * level and, where there is a choice, is not among the site's most recent
     * puzzles. Picked here, by chance, because a writer left to choose keeps
     * coming back to favourites. '' for a grade with no list of topics, where
     * the writer does choose.
     */
    public static function pickTopic(int $userId, string $level): string {
        $grade = self::gradeForUser($userId);
        $topics = self::topicsForGrade($grade);
        $fits = array_values(array_filter(array_keys($topics), static fn(string $t): bool => self::topicFitsLevel($t, $level, $grade)));
        if ($fits === []) {
            return '';
        }
        $recentTags = [];
        foreach (array_slice(PuzzleManagement::listForUser($userId, true), 0, 8) as $p) {
            $recentTags = array_merge($recentTags, PuzzleManagement::topicsOf($p));
        }
        $fresh = array_values(array_filter($fits, static fn(string $t): bool => !in_array($topics[$t]['tag'], $recentTags, true)));
        $pool = $fresh !== [] ? $fresh : $fits;
        return $pool[random_int(0, count($pool) - 1)];
    }

    /**
     * What the writer is told: whose site it is, the level and topic, the
     * child's wish, and the puzzles already there (drafts included, so a draft
     * is not repeated).
     */
    public static function buildBrief(int $userId, string $focus, string $level = self::DEFAULT_LEVEL, string $topic = '', ?array $like = null): array {
        $site = SiteManagement::findByUserId($userId);
        $owner = UserManagement::findById($userId);
        $grade = UserManagement::gradeOf($owner);
        $topics = self::topicsForGrade($grade);
        $puzzles = PuzzleManagement::listForUser($userId, true);
        // listForUser puts drafts first; the briefing wants newest first overall.
        usort($puzzles, static fn(array $a, array $b): int => strcmp((string)$b['created_at'], (string)$a['created_at']) ?: ((int)$b['id'] <=> (int)$a['id']));

        $earlier = [];
        $recent = [];
        foreach ($puzzles as $i => $p) {
            $earlier[] = [
                'title' => (string)$p['title'],
                'topics' => PuzzleManagement::topicsOf($p),
                'difficulty' => (int)$p['difficulty'],
                'teaser' => (string)$p['teaser'],
            ];
            if ($i < self::RECENT_IN_FULL) {
                $md = '# ' . $p['title'] . "\n\n" . trim((string)$p['question_markdown']);
                foreach (['solution_markdown' => 'Solution', 'further_markdown' => 'Go further'] as $col => $heading) {
                    if (trim((string)$p[$col]) !== '') {
                        $md .= "\n\n## " . $heading . "\n\n" . trim((string)$p[$col]);
                    }
                }
                $recent[] = $md;
            }
        }
        $brief = [
            'site_title' => (string)($site['title'] ?? ''),
            'author' => (string)($owner['first_name'] ?? ''),
            'grade' => $grade,
            'level' => $level,
            'topic' => $topics[$topic]['label'] ?? '',
            'topic_tag' => $topics[$topic]['tag'] ?? '',
            'focus' => $focus,
            'earlier' => $earlier,
            'recent' => $recent,
        ];
        // "Another puzzle like this one": the puzzle to take after. Its answer is
        // left out; the new puzzle must be worked out afresh, not copied.
        if ($like !== null) {
            $likeTopics = PuzzleManagement::topicsOf($like);
            if ($brief['topic'] === '' && $likeTopics !== []) {
                // Not one of this grade's listed topics: file the new one where the model is filed.
                $brief['topic'] = $likeTopics[0];
                $brief['topic_tag'] = $likeTopics[0];
            }
            $brief['like'] = '# ' . $like['title'] . "\n\n" . trim((string)$like['question_markdown']);
        }
        return $brief;
    }

    /**
     * A job as the waiting page needs it: its status, the message to show,
     * and where to go next once the puzzle exists (its page on the site).
     * @return array{status:string,message:string,redirect:?string}
     */
    public static function statusFor(array $job): array {
        $status = (string)$job['status'];
        $redirect = null;
        $message = (string)($job['message'] ?? '');
        if ($status === self::STATUS_DONE) {
            $puzzle = !empty($job['puzzle_id']) ? PuzzleManagement::findById((int)$job['puzzle_id']) : null;
            $site = SiteManagement::findByUserId((int)$job['user_id']);
            if ($puzzle !== null && $site !== null) {
                $redirect = SiteResolver::puzzleUrl(SiteResolver::basePathFor($site), (string)$puzzle['slug']);
            } else {
                // The puzzle was made and has since been deleted.
                $redirect = '/manage/?user_id=' . (int)$job['user_id'];
            }
        } elseif ($status === self::STATUS_FAILED && $message === '') {
            $message = 'The puzzle could not be written. Please try again.';
        }
        return ['status' => $status === self::STATUS_IMPORTING ? self::STATUS_RUNNING : $status, 'message' => $message, 'redirect' => $redirect];
    }

    // ---- writes ---------------------------------------------------------------

    /**
     * Start writing a puzzle for $userId's site at $level ('easy', 'medium' or
     * 'hard') on $topic (a key of TOPICS; '' = surprise me, one is picked).
     * $focus is an optional wish in the child's words ("about pizza"). Returns the job id to poll with
     * refresh(). Throws InvalidArgumentException with a message fit for the
     * page when the request cannot be accepted.
     */
    /**
     * Start writing a puzzle for $userId's site that is like an existing one:
     * the same kind of problem at the same level, with a new story and new
     * numbers. The puzzle may be on anyone's site, so long as $ctx can see it.
     * Returns the job id, as start() does.
     */
    public static function startLike(?UserContext $ctx, int $userId, int $puzzleId): int {
        $puzzle = PuzzleManagement::findById($puzzleId);
        $visible = $puzzle !== null && $ctx !== null;
        if ($visible && !ContentAccess::canEdit($ctx, (int)$puzzle['user_id'])) {
            $site = SiteManagement::findByUserId((int)$puzzle['user_id']);
            $visible = !empty($puzzle['is_published']) && $site !== null && !empty($site['is_public']);
        }
        if (!$visible) {
            throw new InvalidArgumentException('That puzzle does not exist.');
        }
        $level = (string)(array_search((int)$puzzle['difficulty'], self::LEVELS, true) ?: self::DEFAULT_LEVEL);
        // Its topic, when that is one this user's grade has in its list at this level.
        $grade = self::gradeForUser($userId);
        $topic = '';
        foreach (self::topicsForGrade($grade) as $key => $t) {
            if (in_array($t['tag'], PuzzleManagement::topicsOf($puzzle), true) && self::topicFitsLevel($key, $level, $grade)) {
                $topic = $key;
                break;
            }
        }
        return self::start($ctx, $userId, '', $level, $topic, $puzzle);
    }

    /**
     * @param ?array $like a puzzles row to take after (see startLike()); callers
     *        outside this class leave it out
     */
    public static function start(?UserContext $ctx, int $userId, string $focus, string $level = self::DEFAULT_LEVEL, string $topic = '', ?array $like = null): int {
        ContentAccess::assertCanEdit($ctx, $userId);
        if (!self::isEnabled()) {
            throw new InvalidArgumentException('The puzzle writer is not set up on this server.');
        }
        if (SiteManagement::findByUserId($userId) === null) {
            throw new InvalidArgumentException('Create the site first.');
        }
        $focus = trim(preg_replace('/\s+/u', ' ', $focus) ?? '');
        if (mb_strlen($focus) > self::MAX_FOCUS_CHARS) {
            throw new InvalidArgumentException('Say what sort of puzzle you want in ' . self::MAX_FOCUS_CHARS . ' characters or fewer.');
        }
        if (!isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException('Pick easy, medium or hard.');
        }
        $grade = self::gradeForUser($userId);
        $topics = self::topicsForGrade($grade);
        if ($topic !== '' && !isset($topics[$topic])) {
            throw new InvalidArgumentException('Pick one of the topics.');
        }
        if ($topic !== '' && !self::topicFitsLevel($topic, $level, $grade)) {
            throw new InvalidArgumentException($topics[$topic]['label'] . ' start at ' . ($topics[$topic]['from'] ?? 'easy') . '. Pick medium or hard, or another topic.');
        }

        // Settle anything left over (a finished or abandoned job) before counting.
        $running = self::findRunningForUser($userId);
        if ($running !== null) {
            $running = self::refresh($ctx, (int)$running['id']);
            if (in_array($running['status'], [self::STATUS_RUNNING, self::STATUS_IMPORTING], true)) {
                throw new InvalidArgumentException('A puzzle is already being written. Give it a minute.');
            }
        }
        if (self::countRecentForUser($userId) >= self::dailyLimit()) {
            throw new InvalidArgumentException('That is ' . self::dailyLimit() . ' puzzles asked for in a day, which is the limit. Try again tomorrow, or write one yourself.');
        }

        $model = trim((string)self::config('PUZZLEGEN_MODEL', ''));
        $st = self::pdo()->prepare(
            'INSERT INTO puzzle_generations (user_id, requested_by_user_id, requested_focus, status, model)
             VALUES (?, ?, ?, ?, ?)'
        );
        if ($topic === '' && $like === null) {
            $topic = self::pickTopic($userId, $level);
        }
        // requested_focus is what the waiting page shows back: "Medium · Fractions".
        // ($topic stays '' for a grade with no list of topics: the writer chooses.)
        $asked = mb_substr(ucfirst($level) . ' · ' . ($topics[$topic]['label'] ?? UserManagement::gradeLabel($grade) . ' puzzle') . ($focus !== '' ? ' · ' . $focus : '')
               . ($like !== null ? ' · like "' . $like['title'] . '"' : ''), 0, 255);
        $st->execute([$userId, $ctx->id, $asked, self::STATUS_RUNNING, $model]);
        $id = (int)self::pdo()->lastInsertId();
        self::log($ctx, 'puzzle_generation.start', ['generation_id' => $id, 'user_id' => $userId, 'grade' => $grade, 'level' => $level, 'topic' => $topic, 'focus' => $focus, 'like_puzzle_id' => $like !== null ? (int)$like['id'] : null]);

        try {
            $dir = self::workDir();
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create ' . $dir);
            }
            $files = self::jobFiles($id);
            $brief = json_encode(self::buildBrief($userId, $focus, $level, $topic, $like), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($files['brief'], $brief) === false) {
                throw new RuntimeException('Cannot write ' . $files['brief']);
            }
            self::launch(['id' => $id, 'model' => $model] + $files);
        } catch (\Throwable $e) {
            self::finish($ctx, $id, self::STATUS_FAILED, null, 'The puzzle writer could not be started.', $e->getMessage());
            throw new RuntimeException('The puzzle writer could not be started. Please tell an admin.');
        }
        return $id;
    }

    /**
     * Bring a job up to date and return its row (see findById()). When the
     * script has finished, this publishes the puzzle on the site;
     * a job with no result after STALE_AFTER_SECONDS is marked failed. Safe to
     * call repeatedly and from two requests at once.
     */
    public static function refresh(?UserContext $ctx, int $id): array {
        $job = self::findById($id);
        if ($job === null) {
            throw new RuntimeException('That puzzle request does not exist.');
        }
        $userId = (int)$job['user_id'];
        ContentAccess::assertCanEdit($ctx, $userId);
        if ($job['status'] !== self::STATUS_RUNNING) {
            return $job;
        }

        $files = self::jobFiles($id);
        if (!is_file($files['result'])) {
            if ((int)$job['age_seconds'] > self::STALE_AFTER_SECONDS) {
                self::finish($ctx, $id, self::STATUS_FAILED, null, 'The puzzle writer took too long. Please try again.', 'no result file');
            } elseif ((int)$job['age_seconds'] > self::DEAD_GRACE_SECONDS && self::processState($files) === 'dead') {
                self::restartOrGiveUp($ctx, $job, $files);
            }
            return self::findById($id);
        }

        // Claim the import, so two polls arriving together make one puzzle.
        $claim = self::pdo()->prepare('UPDATE puzzle_generations SET status = ? WHERE id = ? AND status = ?');
        $claim->execute([self::STATUS_IMPORTING, $id, self::STATUS_RUNNING]);
        if ($claim->rowCount() !== 1) {
            return self::findById($id);
        }

        try {
            $result = json_decode((string)file_get_contents($files['result']), true);
            if (!is_array($result)) {
                throw new RuntimeException('The result file is not valid JSON.');
            }
            if (empty($result['ok'])) {
                self::finish($ctx, $id, self::STATUS_FAILED, null, (string)($result['error'] ?? 'The puzzle could not be written. Please try again.'), 'script reported failure');
            } else {
                $p = (array)($result['puzzle'] ?? []);
                $puzzleId = PuzzleManagement::create($ctx, $userId, [
                    'title' => (string)($p['title'] ?? ''),
                    'teaser' => (string)($p['teaser'] ?? ''),
                    'topics' => array_slice(array_map('strval', (array)($p['topics'] ?? [])), 0, PuzzleManagement::MAX_TOPICS),
                    'difficulty' => (int)($p['difficulty'] ?? PuzzleManagement::MIN_DIFFICULTY),
                    'question_markdown' => (string)($p['question_markdown'] ?? ''),
                    'hint_markdown' => '',            // puzzles no longer have hints
                    // Written puzzles carry no solution: readers work the answer
                    // out, type it in, and it is checked against 'answer'.
                    'solution_markdown' => '',
                    'answer' => mb_substr((string)($p['answer'] ?? ''), 0, 255),
                    'further_markdown' => (string)($p['further_markdown'] ?? ''),
                    'is_published' => true,
                ]);
                self::finish($ctx, $id, self::STATUS_DONE, $puzzleId, '', !empty($result['checked']) ? 'checked' : 'not checked');
            }
        } catch (\Throwable $e) {
            self::finish($ctx, $id, self::STATUS_FAILED, null, 'The puzzle came out in a shape that could not be saved. Please try again.', $e->getMessage());
        }
        return self::findById($id);
    }

    /**
     * A job's script has died without leaving a result (the server killed it,
     * say). Start it again, quietly, if it has not been started MAX_ATTEMPTS
     * times already; otherwise fail the job so its owner can ask again.
     */
    private static function restartOrGiveUp(?UserContext $ctx, array $job, array $files): void {
        $id = (int)$job['id'];
        // One poll at a time decides: the waiting page and another tab may both be asking.
        $lock = @fopen($files['attempt'], 'c+');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            if (is_file($files['result']) || self::processState($files) !== 'dead') {
                return;                                   // it finished, or someone restarted it, while we waited
            }
            $attempts = max(1, (int)stream_get_contents($lock));
            if ($attempts >= self::MAX_ATTEMPTS || !is_file($files['brief'])) {
                self::finish($ctx, $id, self::STATUS_FAILED, null, 'The puzzle writer stopped before it finished. Please try again.', 'process died, attempt ' . $attempts);
                return;
            }
            ftruncate($lock, 0);
            rewind($lock);
            fwrite($lock, (string)($attempts + 1));
            fflush($lock);
            @unlink($files['pid']);
            @file_put_contents($files['log'], date('H:i:s') . " the process died; starting again (attempt " . ($attempts + 1) . ")\n", FILE_APPEND);
            self::log($ctx, 'puzzle_generation.restart', ['generation_id' => $id, 'attempt' => $attempts + 1]);
            self::launch(['id' => $id, 'model' => (string)$job['model']] + $files);
        } catch (\Throwable $e) {
            self::finish($ctx, $id, self::STATUS_FAILED, null, 'The puzzle writer stopped before it finished. Please try again.', 'restart failed: ' . $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Give up on a job that is still being written: its process is stopped and
     * the job is marked failed, so its owner can ask for another at once. The
     * owner or an admin may do it. Nothing happens to a job already finished.
     */
    public static function cancel(?UserContext $ctx, int $id): void {
        $job = self::findById($id);
        if ($job === null) {
            throw new RuntimeException('That puzzle request does not exist.');
        }
        ContentAccess::assertCanEdit($ctx, (int)$job['user_id']);
        if ($job['status'] !== self::STATUS_RUNNING) {
            return;
        }
        $files = self::jobFiles($id);
        $pid = (int)@file_get_contents($files['pid']);
        if ($pid > 1 && self::processState($files) === 'alive' && function_exists('posix_kill')) {
            @posix_kill($pid, 15);
        }
        self::finish($ctx, $id, self::STATUS_FAILED, null, 'This puzzle was cancelled.', 'cancelled by user ' . ($ctx ? $ctx->id : 0));
    }

    /**
     * Close a job. $message is shown to the child (the reason for a failure,
     * empty otherwise); $detail only goes to the activity log.
     */
    private static function finish(?UserContext $ctx, int $id, string $status, ?int $puzzleId, string $message, string $detail): void {
        $st = self::pdo()->prepare(
            'UPDATE puzzle_generations SET status = ?, puzzle_id = ?, message = ?, finished_at = NOW() WHERE id = ?'
        );
        $st->execute([$status, $puzzleId, mb_substr($message, 0, 1000), $id]);
        self::log($ctx, $status === self::STATUS_DONE ? 'puzzle_generation.done' : 'puzzle_generation.fail',
            ['generation_id' => $id, 'puzzle_id' => $puzzleId, 'detail' => mb_substr($detail, 0, 500)]);

        // The log is kept after a failure, for whoever has to find out why.
        $files = self::jobFiles($id);
        @unlink($files['brief']);
        @unlink($files['result']);
        @unlink($files['pid']);
        @unlink($files['attempt']);
        if ($status === self::STATUS_DONE) {
            @unlink($files['log']);
        }
    }

    // ---- launching the script ---------------------------------------------------

    /** The environment the script (and the claude command, when that is used) runs with. */
    private static function childEnvironment(string $claudeBin): array {
        // A web server's environment is often nearly empty; claude needs to know
        // whose it is (HOME and USER) to find its login.
        $account = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid()) ?: []) : [];
        $home = (string)getenv('HOME') ?: (string)($account['dir'] ?? '');
        $user = (string)getenv('USER') ?: (string)($account['name'] ?? '');
        $path = array_filter([
            strpos($claudeBin, '/') !== false ? dirname($claudeBin) : '',
            (string)getenv('PATH'),
            '/usr/local/bin:/usr/bin:/bin',
        ], static fn(string $p): bool => $p !== '');
        $env = ['HOME' => $home, 'USER' => $user, 'LOGNAME' => $user, 'PATH' => implode(':', $path), 'LANG' => 'en_US.UTF-8'];
        foreach ((array)self::config('PUZZLEGEN_ENV', []) as $name => $value) {
            $env[(string)$name] = (string)$value;
        }
        // In the environment, not on the command line, where `ps` would show it.
        $apiKey = trim((string)self::config('ANTHROPIC_API_KEY', ''));
        if ($apiKey !== '') {
            $env['ANTHROPIC_API_KEY'] = $apiKey;
        }
        return $env;
    }

    /** Start generate_puzzle.py detached from this request; returns at once. */
    private static function launch(array $job): void {
        if (self::$launcherForTesting !== null) {
            (self::$launcherForTesting)($job);
            return;
        }
        $claude = trim((string)self::config('CLAUDE_BIN', ''));
        $python = trim((string)self::config('PYTHON_BIN', '')) ?: 'python3';
        $args = [$python, __DIR__ . '/puzzlegen/generate_puzzle.py', '--brief', $job['brief'], '--out', $job['result']];
        if ($claude !== '') {
            $args[] = '--claude';
            $args[] = $claude;
        }
        if ($job['model'] !== '') {
            $args[] = '--model';
            $args[] = $job['model'];
        }
        // If the script ends without a result because it could not run at all
        // (Python missing, a crash before it starts), leave one saying so, so
        // the job fails now. Not when it was killed by a signal (exit status
        // above 128): then nothing is written, refresh() sees a dead process
        // with no result, and starts the job again.
        $fallback = '{"ok":false,"error":"The puzzle writer could not be started. Please tell an admin."}';
        $inner = implode(' ', array_map('escapeshellarg', $args))
               . '; rc=$?; [ -f ' . escapeshellarg($job['result']) . ' ] || [ "$rc" -gt 128 ] || printf %s ' . escapeshellarg($fallback) . ' > ' . escapeshellarg($job['result']);
        // nohup + & so the script outlives this request; the shell returns
        // immediately. setsid, where there is one, gives it a session of its
        // own, so a signal sent to the web server's process group passes it by.
        // The log is appended to: a restarted job continues the same file.
        $setsid = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' : '';
        $cmd = 'nohup ' . $setsid . 'sh -c ' . escapeshellarg($inner) . ' >> ' . escapeshellarg($job['log']) . ' 2>&1 < /dev/null &';
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes, self::workDir(), self::childEnvironment($claude));
        if (!is_resource($proc)) {
            throw new RuntimeException('proc_open failed');
        }
        proc_close($proc);
    }
}
