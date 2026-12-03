<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/ApplicationUI.php';
require_once __DIR__ . '/SiteManagement.php';
require_once __DIR__ . '/SiteResolver.php';
require_once __DIR__ . '/MarkdownRenderer.php';
require_once __DIR__ . '/PuzzleManagement.php';
require_once __DIR__ . '/PuzzleAnswerManagement.php';
require_once __DIR__ . '/TrophyManagement.php';
require_once __DIR__ . '/LeaderboardManagement.php';
require_once __DIR__ . '/TeamManagement.php';
require_once __DIR__ . '/PuzzleGenerationManagement.php';
require_once __DIR__ . '/UserManagement.php';
require_once __DIR__ . '/Avatars.php';

/**
 * Chrome and reusable fragments for the PUBLIC pages: a child's puzzle site
 * and the directory of sites on the main host. Distinct from ApplicationUI,
 * which is the authoring/admin chrome. Every fragment is a function returning
 * HTML so the same markup can be reused across pages.
 */
final class SiteUI {

    private static function h($s): string {
        return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
    }

    /** Inline CSS variables for the site's colour scheme (light and dark theme). */
    public static function accentStyle(array $site): string {
        $scheme = SiteManagement::ACCENTS[$site['accent_color']] ?? SiteManagement::ACCENTS[SiteManagement::DEFAULT_ACCENT];
        $css = ':root{';
        foreach (['color' => 'accent', 'paper' => 'paper', 'ink' => 'ink', 'muted' => 'muted', 'line' => 'line', 'soft' => 'soft'] as $key => $variable) {
            $css .= '--' . $variable . ':light-dark(' . $scheme[$key][0] . ',' . $scheme[$key][1] . ');';
        }
        return $css . '}';
    }

    /** <head> shared by every public page. $extraHead is trusted HTML. */
    private static function headHtml(string $fullTitle, string $extraHead = ''): string {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
             . '<title>' . self::h($fullTitle) . '</title>'
             . ApplicationUI::cssLink('/site.css')
             . $extraHead
             . '</head><body class="site">';
    }

    /**
     * Open a page of a child's site.
     *
     * @param array  $site         sites row
     * @param string $basePath     '' or '/{slug}'
     * @param bool   $canEdit      viewer is the owner or an admin
     * @param string $title        page title (without the site name); '' on the homepage
     * @param string $canonicalUrl absolute URL of this page at the site's canonical address
     * @param array  $ownerActions [['label' => ..., 'url' => ..., 'method' => 'get'|'post', 'fields' => [...], 'confirm' => ?, 'danger' => bool], ...]
     */
    public static function headerHtml(array $site, string $basePath, bool $canEdit, string $title, string $canonicalUrl, array $ownerActions): void {
        $siteTitle = (string)$site['title'];
        $extraHead = '<style>' . self::accentStyle($site) . '</style>'
                   . '<link rel="canonical" href="' . self::h($canonicalUrl) . '">'
                   . '<link rel="alternate" type="application/rss+xml" title="' . self::h($siteTitle) . '" href="' . self::h(SiteResolver::feedUrl($basePath)) . '">';
        echo self::headHtml($title === '' ? $siteTitle : $title . ' · ' . $siteTitle, $extraHead);

        if ($canEdit) {
            echo self::ownerToolbarHtml($site, $ownerActions);
        }

        $owner = UserManagement::findById((int)$site['user_id']);
        echo '<header class="site-header">';
        echo '<a class="brand" href="' . self::h(SiteResolver::homeUrl($basePath)) . '">'
           . Avatars::svg((string)($owner['avatar'] ?? ''), 44, (string)($owner['first_name'] ?? ''))
           . '<span>' . self::h($siteTitle)
           . '<small class="brand-grade">' . self::h(UserManagement::gradeLabel(UserManagement::gradeOf($owner))) . '</small></span></a>';
        echo '<nav class="site-nav">'
           . '<a href="' . self::h(SiteResolver::archiveUrl($basePath)) . '">All puzzles</a>'
           . '<a href="' . self::h(SiteResolver::aboutUrl($basePath)) . '">About</a>'
           . '<a href="' . self::h(SiteResolver::leaderboardUrl($basePath)) . '">Leaderboard</a>'
           . self::writeMeAPuzzleLinkHtml()
           . self::viewerChipHtml($site)
           . '</nav>';
        echo '</header>';
        echo '<main class="site-main">';
        echo self::newTrophiesHtml(TrophyManagement::takeFlash());
        if (empty($site['is_public'])) {
            echo '<p class="notice">This site is not public yet. Only you and the admins can see it.</p>';
        }
    }

    /** True when the person looking can ask for a puzzle to be written for their own site. */
    private static function viewerCanAskForPuzzles(): bool {
        $me = current_user();
        return $me !== null && PuzzleGenerationManagement::isEnabled() && SiteManagement::findByUserId((int)$me['id']) !== null;
    }

    /**
     * "Write me a puzzle", for the top of every page: it leads to the form on
     * the visitor's own My Puzzles page, whichever site they are looking at.
     * '' when they cannot ask for one.
     */
    public static function writeMeAPuzzleLinkHtml(): string {
        return self::viewerCanAskForPuzzles()
            ? '<a class="nav-write" href="/manage/#write-me-a-puzzle">✦ Write me a puzzle</a>'
            : '';
    }

    /**
     * The same request as a small form, shown inside the answer box once a
     * puzzle has been solved, so the next one is a click away. The new puzzle
     * goes on the visitor's own site. Posts to manage/puzzle_generate_eval.php
     * like the full form on My Puzzles. '' when they cannot ask for one.
     */
    public static function writeMeAPuzzleInlineHtml(): string {
        if (!self::viewerCanAskForPuzzles()) {
            return '';
        }
        $html = '<div class="write-next"><h3>Ready for another? Get a new puzzle written for your site</h3>'
              . '<form method="post" action="/manage/puzzle_generate_eval.php" class="write-next-form">'
              . '<input type="hidden" name="csrf" value="' . self::h(csrf_token()) . '">'
              . '<input type="hidden" name="user_id" value="' . (int)current_user()['id'] . '">'
              . '<span class="write-next-levels" role="group" aria-label="How hard?">';
        foreach (PuzzleGenerationManagement::LEVELS as $level => $stars) {
            $html .= '<label><input type="radio" name="level" value="' . self::h($level) . '"'
                   . ($level === PuzzleGenerationManagement::DEFAULT_LEVEL ? ' checked' : '') . '><span>' . self::h(ucfirst($level)) . '</span></label>';
        }
        $html .= '</span>';
        // Fourth and fifth graders choose a topic; for other grades one is chosen for them.
        $grade = UserManagement::gradeOf(current_user());
        if (PuzzleGenerationManagement::gradeChoosesTopic($grade)) {
            $html .= '<label class="visually-hidden" for="write-next-topic">About what?</label>'
                   . '<select name="topic" id="write-next-topic"><option value="">Surprise me</option>';
            foreach (PuzzleGenerationManagement::topicsForGrade($grade) as $key => $topic) {
                $from = $topic['from'] ?? 'easy';
                $html .= '<option value="' . self::h($key) . '">' . self::h($topic['label']) . ($from !== 'easy' ? ' (' . self::h($from) . ' or harder)' : '') . '</option>';
            }
            $html .= '</select>';
        }
        return $html . '<button type="submit">✦ Write me a puzzle</button></form></div>';
    }

    /**
     * "Generate another puzzle like this one", under a puzzle: a new puzzle of
     * the same kind and level is written for the visitor's own site. '' when
     * they cannot ask for one.
     */
    public static function anotherLikeThisHtml(array $puzzle): string {
        if (!self::viewerCanAskForPuzzles()) {
            return '';
        }
        return '<form method="post" action="/manage/puzzle_generate_eval.php" class="another-like-this">'
             . '<input type="hidden" name="csrf" value="' . self::h(csrf_token()) . '">'
             . '<input type="hidden" name="user_id" value="' . (int)current_user()['id'] . '">'
             . '<input type="hidden" name="like" value="' . (int)$puzzle['id'] . '">'
             . '<button type="submit">✦ Generate another puzzle like this one</button>'
             . '<span>It goes on your own site.</span>'
             . '</form>';
    }

    /**
     * The signed-in visitor, shown at the end of the navigation: their picture
     * and name, leading to their own site (or to choosing a picture, on their
     * own site). '' when nobody is signed in.
     */
    private static function viewerChipHtml(array $site): string {
        $me = current_user();
        if (!$me) {
            return '';
        }
        $onOwnSite = (int)$me['id'] === (int)$site['user_id'];
        $mine = $onOwnSite ? null : SiteManagement::findByUserId((int)$me['id']);
        $url = $mine !== null ? SiteResolver::publicHomeUrl($mine) : '/profile/look.php';
        $title = $mine !== null ? 'Go to my site' : 'Change my picture and colours';
        return '<a class="viewer-chip" href="' . self::h($url) . '" title="' . self::h($title) . '">'
             . Avatars::svg((string)($me['avatar'] ?? ''), 28, (string)$me['first_name'])
             . '<span>' . self::h($me['first_name']) . '</span></a>';
    }

    // ---- trophies ---------------------------------------------------------

    /** One trophy's picture. Not-yet-won trophies are drawn grey by the stylesheet. */
    public static function trophyIconSvg(string $icon): string {
        $shapes = [
            'star'  => '<path d="M32 6 L39.6 22.6 L57.7 24.7 L44.3 37.1 L47.9 55 L32 46 L16.1 55 L19.7 37.1 L6.3 24.7 L24.4 22.6 Z" class="t-main"/>'
                     . '<path d="M32 17 L36 26.5 L46 27.6 L38.6 34.3 L40.6 44 L32 39 Z" class="t-shine"/>',
            'medal' => '<path d="M20 4 H30 L36 24 H26 Z M44 4 H34 L28 24 H38 Z" class="t-ribbon"/>'
                     . '<circle cx="32" cy="40" r="18" class="t-main"/><circle cx="32" cy="40" r="12" class="t-shine"/>'
                     . '<path d="M32 31 L34.6 36.8 L41 37.5 L36.2 41.8 L37.6 48 L32 44.8 L26.4 48 L27.8 41.8 L23 37.5 L29.4 36.8 Z" class="t-main"/>',
            'cup'   => '<path d="M17 10 H47 V22 Q47 38 32 40 Q17 38 17 22 Z" class="t-main"/>'
                     . '<path d="M17 14 H9 Q8 28 20 30 M47 14 H55 Q56 28 44 30" class="t-handle"/>'
                     . '<path d="M22 14 H29 V30 Q23 27 22 20 Z" class="t-shine"/>'
                     . '<path d="M28 40 H36 V48 H28 Z M20 48 H44 V56 H20 Z" class="t-main"/>',
            'rosette' => '<path d="M22 36 L14 60 L24 54 L30 62 L34 40 Z M42 36 L50 60 L40 54 L34 62 L30 40 Z" class="t-ribbon"/>'
                     . '<path d="M32 4 L37 9 L44 7 L46 14 L53 16 L51 23 L56 28 L51 33 L53 40 L46 42 L44 49 L37 47 L32 52 L27 47 L20 49 L18 42 L11 40 L13 33 L8 28 L13 23 L11 16 L18 14 L20 7 L27 9 Z" class="t-main"/>'
                     . '<circle cx="32" cy="28" r="12" class="t-shine"/>'
                     . '<path d="M26 28 L30.5 32.5 L39 23.5" fill="none" class="t-tick"/>',
            'crown' => '<path d="M8 46 L6 18 L20 30 L32 10 L44 30 L58 18 L56 46 Z" class="t-main"/>'
                     . '<path d="M8 48 H56 V56 H8 Z" class="t-main"/>'
                     . '<circle cx="32" cy="38" r="4.5" class="t-shine"/><circle cx="18" cy="40" r="3" class="t-shine"/><circle cx="46" cy="40" r="3" class="t-shine"/>',
        ];
        return '<svg class="trophy-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="48" height="48" aria-hidden="true">'
             . ($shapes[$icon] ?? $shapes['star']) . '</svg>';
    }

    /**
     * A user's trophy shelf: every trophy there is, the ones not won yet
     * greyed out with what it takes to win them.
     * @param array $shelf rows from TrophyManagement::shelfFor()
     */
    public static function trophyShelfHtml(array $shelf, string $heading): string {
        $won = count(array_filter($shelf, static fn(array $t): bool => $t['won']));
        $html = '<section class="trophies"><h2>' . self::h($heading) . ' <span class="trophy-count">' . $won . ' of ' . count($shelf) . '</span></h2><ul class="trophy-shelf">';
        foreach ($shelf as $t) {
            $html .= '<li class="trophy' . ($t['won'] ? ' won' : '') . '">' . self::trophyIconSvg($t['icon'])
                   . '<b>' . self::h($t['title']) . '</b>'
                   . '<span>' . ($t['won'] ? 'Won!' : self::h($t['how']) . ' <i>(' . (int)$t['progress'] . ' of ' . (int)$t['needs'] . ')</i>') . '</span></li>';
        }
        return $html . '</ul></section>';
    }

    /** The banner (and fireworks, see main.js) for trophies just won. '' when there are none. */
    public static function newTrophiesHtml(array $trophies): string {
        if ($trophies === []) {
            return '';
        }
        $html = '<div class="trophy-banner" data-celebrate role="status"><p class="trophy-banner-title">You won '
              . (count($trophies) === 1 ? 'a trophy' : count($trophies) . ' trophies') . '!</p><ul class="trophy-shelf">';
        foreach ($trophies as $t) {
            $html .= '<li class="trophy won">' . self::trophyIconSvg((string)$t['icon']) . '<b>' . self::h($t['title']) . '</b><span>' . self::h($t['how']) . '</span></li>';
        }
        return $html . '</ul></div>';
    }

    /**
     * Close a page of a child's site.
     * @param bool $canEdit        viewer is the owner or an admin
     * @param ?string $directoryUrl where the list of all sites is, or null to
     *                              leave it out (on a site's custom domain)
     */
    public static function footerHtml(array $site, string $basePath, ?array $owner, bool $canEdit, ?string $directoryUrl): void {
        $by = $owner ? trim((string)($owner['first_name'] ?? '')) : '';
        $here = (string)($_SERVER['REQUEST_URI'] ?? '/');
        echo '</main>';
        echo '<footer class="site-footer">';
        // "Eve's Math Puzzles" already says whose it is; "Number Fun by Eve" needs the name.
        $titleNamesOwner = $by !== '' && mb_stripos((string)$site['title'], $by) !== false;
        echo '<span>' . self::h($site['title']) . ($by !== '' && !$titleNamesOwner ? ' by ' . self::h($by) : '') . '</span>';
        echo '<span class="site-footer-links">';
        echo '<a href="' . self::h(SiteResolver::feedUrl($basePath)) . '">RSS</a>';
        if ($directoryUrl !== null) {
            echo '<a href="' . self::h($directoryUrl) . '">More puzzle sites</a>';
        }
        if (current_user()) {
            if ($canEdit) {
                echo '<a href="/manage/?user_id=' . (int)$site['user_id'] . '">Manage</a>';
            }
            echo '<a href="/profile/look.php">My look</a>';
            echo '<a href="/logout.php">Log out</a>';
        } else {
            // Cookies are per hostname, so the owner may be signed in on the
            // main site yet anonymous on their own domain; this is their way in.
            echo '<a href="/login.php?next=' . self::h(urlencode($here)) . '">Log in</a>';
        }
        echo '</span>';
        echo '</footer>';
        echo ApplicationUI::jsScript('/main.js');
        echo '</body></html>';
    }

    /** The slim bar an owner/admin sees above their own site. */
    public static function ownerToolbarHtml(array $site, array $actions): string {
        $html = '<div class="owner-bar"><div class="owner-bar-inner">';
        $html .= '<span class="owner-bar-label">Your site</span>';
        $html .= '<a class="owner-bar-link" href="/manage/?user_id=' . (int)$site['user_id'] . '">Manage</a>';
        foreach ($actions as $a) {
            $label = self::h($a['label']);
            $cls = 'owner-bar-link' . (!empty($a['danger']) ? ' danger' : '');
            if (($a['method'] ?? 'get') === 'post') {
                $html .= '<form method="post" action="' . self::h($a['url']) . '" class="owner-bar-form">'
                       . '<input type="hidden" name="csrf" value="' . self::h(csrf_token()) . '">';
                foreach ($a['fields'] ?? [] as $name => $value) {
                    $html .= '<input type="hidden" name="' . self::h($name) . '" value="' . self::h($value) . '">';
                }
                $html .= '<button type="submit" class="' . $cls . '"' . (!empty($a['confirm']) ? ' data-confirm="' . self::h($a['confirm']) . '"' : '') . '>' . $label . '</button></form>';
            } else {
                $html .= '<a class="' . $cls . '" href="' . self::h($a['url']) . '">' . $label . '</a>';
            }
        }
        $html .= '<a class="owner-bar-link owner-bar-right" href="/logout.php">Log out</a>';
        $html .= '</div></div>';
        return $html;
    }

    /** Rendered Markdown, or '' when empty. $extraClass adds to the wrapper's class. */
    public static function proseHtml(string $markdown, string $extraClass = ''): string {
        $html = MarkdownRenderer::toHtml($markdown);
        return $html === '' ? '' : '<div class="prose' . ($extraClass !== '' ? ' ' . self::h($extraClass) : '') . '">' . $html . '</div>';
    }

    /** "★★" with a spoken label, for a 1-3 difficulty. */
    public static function starsHtml(int $difficulty): string {
        $n = max(PuzzleManagement::MIN_DIFFICULTY, min(PuzzleManagement::MAX_DIFFICULTY, $difficulty));
        return '<span class="stars" role="img" aria-label="' . $n . ' out of ' . PuzzleManagement::MAX_DIFFICULTY . ' stars">' . str_repeat('★', $n) . '</span>';
    }

    /**
     * A whole puzzle: topics and stars, title, the question, the solution
     * folded away, the "Your answer" box, and the "go further"
     * follow-up. Parts the author left empty are skipped.
     *
     * @param ?array $answering null = no answer box (nobody signed in, or the
     *        puzzle has no answer to check); otherwise ['solved' => bool,
     *        'can_edit' => bool, 'solvers' => int, 'explanations' => rows|null] for the signed-in
     *        reader, from SitePages. 'explanations' is null for a reader who
     *        may not see them yet (they have not solved the puzzle).
     */
    public static function puzzleArticleHtml(array $puzzle, ?array $answering = null): string {
        $topics = PuzzleManagement::topicsOf($puzzle);
        $html = '<article class="puzzle">';
        $html .= '<div class="meta">' . self::h(implode(' · ', $topics)) . self::starsHtml((int)$puzzle['difficulty'])
               . ' <span class="level">' . self::h(PuzzleManagement::DIFFICULTY_LABELS[(int)$puzzle['difficulty']] ?? '') . '</span></div>';
        $html .= '<h1>' . self::h($puzzle['title'])
               . (empty($puzzle['is_published']) ? ' <span class="badge-draft">Draft</span>' : '') . '</h1>';
        $html .= self::proseHtml((string)$puzzle['question_markdown'], 'puzzle-question');
        // Hints are switched off: a puzzle's hint_markdown, where an older one
        // has it, is not shown to anyone.
        // A puzzle readers can answer keeps its solution back until they have
        // solved it (answer_eval.php hands it over then); otherwise it is there
        // to open, as before.
        $holdSolution = $answering !== null && empty($answering['solved']) && empty($answering['can_edit']);
        $html .= '<div data-answer-solution>' . ($holdSolution ? '' : self::solutionHtml($puzzle)) . '</div>';
        if ($answering !== null) {
            $html .= self::answerBoxHtml($puzzle, $answering);
        }
        $further = MarkdownRenderer::toHtml((string)$puzzle['further_markdown']);
        if ($further !== '') {
            $html .= '<section><h2>Go further</h2><div class="prose">' . $further . '</div></section>';
        }
        return $html . '</article>';
    }

    /** The folded-away solution of a puzzle, or '' when it has none. */
    public static function solutionHtml(array $puzzle): string {
        $solution = MarkdownRenderer::toHtml((string)$puzzle['solution_markdown']);
        return $solution === '' ? '' : '<details><summary>Solution</summary><div class="prose">' . $solution . '</div></details>';
    }

    /**
     * Where a reader types their answer. main.js posts it to /answer_eval.php
     * and shows the verdict (and the fireworks); without JavaScript the form
     * posts normally and the verdict comes back in ?answer=.
     */
    private static function answerBoxHtml(array $puzzle, array $answering): string {
        $solved = !empty($answering['solved']);
        $solvers = (int)($answering['solvers'] ?? 0);
        $verdict = (string)($_GET['answer'] ?? '');
        $message = $solved ? 'You solved this one!' : '';
        $state = $solved ? 'right' : '';
        if ($verdict === 'wrong' && !$solved) {
            $message = 'Not quite. Have another think and try again.';
            $state = 'wrong';
        }
        return '<section class="answer-box' . ($solved ? ' solved' : '') . '" id="answer">'
             . '<h2>Your answer</h2>'
             . '<form method="post" action="/answer_eval.php" class="answer-form" data-answer-form>'
             . '<input type="hidden" name="csrf" value="' . self::h(csrf_token()) . '">'
             . '<input type="hidden" name="id" value="' . (int)$puzzle['id'] . '">'
             . '<input type="hidden" name="back" value="' . self::h((string)($_SERVER['REQUEST_URI'] ?? '/')) . '">'
             . '<label class="visually-hidden" for="answer-input">Your answer</label>'
             . '<input type="text" id="answer-input" name="answer" maxlength="' . AnswerChecker::MAX_LENGTH . '" autocomplete="off" inputmode="text" placeholder="Type your answer" required>'
             . '<button type="submit">Check my answer</button>'
             . '<label class="answer-explain" for="answer-explanation">How did you work it out? <span>(if you like)</span></label>'
             . '<textarea id="answer-explanation" name="explanation" rows="3" maxlength="' . PuzzleAnswerManagement::MAX_EXPLANATION . '" placeholder="Tell everyone your thinking"></textarea>'
             . '</form>'
             . '<p class="answer-verdict' . ($state !== '' ? ' ' . $state : '') . '" data-answer-verdict role="status" aria-live="polite">' . self::h($message) . '</p>'
             . '<p class="answer-solvers" data-answer-solvers>' . self::h(self::solversLabel($solvers)) . '</p>'
             . '<div data-answer-next>' . ($solved ? self::writeMeAPuzzleInlineHtml() : '') . '</div>'
             . '<div data-answer-explanations>' . (isset($answering['explanations']) ? self::explanationsHtml($answering['explanations']) : '') . '</div>'
             . '</section>';
    }

    /**
     * How the people who solved a puzzle say they worked it out: each one's
     * picture, first name and explanation. Only shown to readers who have
     * solved it themselves (and the owner), so it does not give the answer
     * away; for them it is always there, saying so when nobody has explained
     * yet. Explanations are children's own words: shown as plain text.
     * @param array $explanations rows from PuzzleAnswerManagement::explanationsFor()
     */
    public static function explanationsHtml(array $explanations): string {
        $me = (int)(current_user()['id'] ?? 0);
        $html = '<h3>How people worked it out</h3>';
        $mine = array_filter($explanations, static fn(array $e): bool => (int)$e['user_id'] === $me);
        if ($explanations === []) {
            return $html . '<p class="explanations-empty">Nobody has explained how they did it yet. Be the first: write yours in the box above and check your answer again.</p>';
        }
        $html .= '<ul class="explanations">';
        foreach ($explanations as $e) {
            $own = (int)$e['user_id'] === $me;
            $html .= '<li>' . Avatars::svg((string)$e['avatar'], 36, (string)$e['first_name'])
                   . '<div><b>' . self::h($e['first_name']) . ($own ? ' <span class="you">(you)</span>' : '') . '</b>'
                   . '<p>' . nl2br(self::h($e['explanation'])) . '</p></div></li>';
        }
        $html .= '</ul>';
        if ($mine === [] && $me > 0) {
            $html .= '<p class="explanations-empty">Want to add yours? Write it in the box above and check your answer again.</p>';
        }
        return $html;
    }

    public static function solversLabel(int $n): string {
        if ($n === 0) {
            return 'Nobody has solved this yet. Be the first!';
        }
        return $n === 1 ? '1 person has solved this.' : $n . ' people have solved this.';
    }

    /** The one or two sentences shown under a puzzle's title in lists. */
    public static function teaserOf(array $puzzle): string {
        $teaser = trim((string)($puzzle['teaser'] ?? ''));
        return $teaser !== '' ? $teaser : MarkdownRenderer::excerpt((string)$puzzle['question_markdown'], 160);
    }

    /**
     * Puzzles as linked titles with their teasers. Drafts (owner only) get a
     * badge; the ones the reader has solved ($solvedIds: id => true) get a tick.
     */
    public static function puzzleListHtml(array $puzzles, string $basePath, array $solvedIds = []): string {
        $html = '<div class="puzzle-list">';
        foreach ($puzzles as $p) {
            $html .= '<p><a href="' . self::h(SiteResolver::puzzleUrl($basePath, (string)$p['slug'])) . '">' . self::h($p['title']) . '</a>'
                   . self::starsHtml((int)$p['difficulty'])
                   . (isset($solvedIds[(int)$p['id']]) ? ' <span class="solved-tick" title="You solved this">✓ solved</span>' : '')
                   . (empty($p['is_published']) ? ' <span class="badge-draft">Draft</span>' : '')
                   . '<br>' . self::h(self::teaserOf($p)) . '</p>';
        }
        return $html . '</div>';
    }

    /** "Newer" / "older" links at the bottom of a puzzle page. */
    public static function olderNewerHtml(?array $older, ?array $newer, string $basePath): string {
        if ($older === null && $newer === null) {
            return '';
        }
        $html = '<nav class="older-newer" aria-label="More puzzles">';
        if ($older !== null) {
            $html .= '<a class="older" href="' . self::h(SiteResolver::puzzleUrl($basePath, (string)$older['slug'])) . '"><span>Earlier puzzle</span>' . self::h($older['title']) . '</a>';
        }
        if ($newer !== null) {
            $html .= '<a class="newer" href="' . self::h(SiteResolver::puzzleUrl($basePath, (string)$newer['slug'])) . '"><span>Next puzzle</span>' . self::h($newer['title']) . '</a>';
        }
        return $html . '</nav>';
    }

    public static function countLabel(int $n, string $noun): string {
        $plural = $noun === 'person' ? 'people' : (substr($noun, -1) === 'y' ? substr($noun, 0, -1) . 'ies' : $noun . 's');
        return $n . ' ' . ($n === 1 ? $noun : $plural);
    }

    /**
     * "Everyone | Teams": the two boards, with the one being shown marked.
     * Shown only once there is a team to have a board for.
     */
    private static function leaderboardTabsHtml(string $basePath, bool $onTeams): string {
        if (!TeamManagement::hasTeams()) {
            return '';
        }
        return '<nav class="lb-tabs" aria-label="Leaderboards">'
             . '<a href="' . self::h(SiteResolver::leaderboardUrl($basePath)) . '"' . ($onTeams ? '' : ' aria-current="page"') . '>Everyone</a>'
             . '<a href="' . self::h(SiteResolver::teamLeaderboardUrl($basePath)) . '"' . ($onTeams ? ' aria-current="page"' : '') . '>Teams</a>'
             . '</nav>';
    }

    /** How points are won, printed under both boards. */
    private static function pointsRulesHtml(): string {
        $worth = LeaderboardManagement::SOLVE_POINTS;
        return '<section class="lb-rules"><h2>How to get points</h2><ul>'
             . '<li>Solve a puzzle, on your own site or anyone else\'s: <b>' . $worth[1] . '</b> for an easy one, <b>' . $worth[2] . '</b> for a medium one, <b>' . $worth[3] . '</b> for a hard one.</li>'
             . '<li>Every time someone else solves one of <em>your</em> puzzles: <b>' . LeaderboardManagement::AUTHOR_POINTS . '</b> for you.</li>'
             . '</ul><p class="small">Each puzzle counts once. This is one board for all the sites.</p></section>';
    }

    /**
     * The leaderboard table and how points are won. The same on every site;
     * the row of whoever is looking is marked. $basePath is the site it is
     * being shown inside ('' on the main site), for the link to the team board.
     * @param array $standings rows from LeaderboardManagement::standings()
     */
    public static function leaderboardHtml(array $standings, string $basePath = ''): string {
        $me = (int)(current_user()['id'] ?? 0);
        $html = '<h1>Leaderboard</h1>' . self::leaderboardTabsHtml($basePath, false);
        if ($standings === []) {
            return $html . '<p class="empty">Nobody is on the board yet.</p>';
        }
        $teamNames = TeamManagement::teamNamesByUser();
        $grades = UserManagement::gradesByUser();
        $html .= '<ol class="leaderboard">';
        foreach ($standings as $row) {
            $mine = $row['user_id'] === $me;
            $home = SiteResolver::publicHomeUrl(['slug' => $row['slug'], 'domain' => $row['domain']]);
            $html .= '<li class="' . ($row['rank'] <= 3 && $row['points'] > 0 ? 'top top-' . $row['rank'] : '') . ($mine ? ' me' : '') . '">'
                   . '<span class="lb-rank">' . $row['rank'] . '</span>'
                   . Avatars::svg($row['avatar'], 48, $row['first_name'])
                   . '<span class="lb-who"><a href="' . self::h($home) . '">' . self::h($row['first_name']) . '</a>' . ($mine ? ' <i>(you)</i>' : '')
                   . '<small>' . self::h(UserManagement::gradeLabel($grades[$row['user_id']] ?? UserManagement::DEFAULT_GRADE))
                   . ' · ' . self::countLabel($row['solved'], 'puzzle') . ' solved'
                   . ($row['trophies'] > 0 ? ' · ' . self::countLabel($row['trophies'], 'trophy') : '')
                   . (isset($teamNames[$row['user_id']]) ? ' · ' . self::h($teamNames[$row['user_id']]) : '') . '</small></span>'
                   . '<span class="lb-points"><b>' . $row['points'] . '</b> ' . ($row['points'] === 1 ? 'point' : 'points') . '</span>'
                   . '</li>';
        }
        return $html . '</ol>' . self::pointsRulesHtml();
    }

    /**
     * The team leaderboard: each team's points are the sum of its members',
     * who are listed under it with what each brings. The team of whoever is
     * looking is marked.
     * @param array $standings rows from TeamManagement::standings()
     */
    public static function teamLeaderboardHtml(array $standings, string $basePath = ''): string {
        $me = (int)(current_user()['id'] ?? 0);
        $html = '<h1>Team leaderboard</h1>' . self::leaderboardTabsHtml($basePath, true);
        if ($standings === []) {
            return $html . '<p class="empty">There are no teams yet.</p>'
                 . '<p><a href="' . self::h(SiteResolver::leaderboardUrl($basePath)) . '">Back to the leaderboard</a></p>';
        }
        $html .= '<ol class="leaderboard team-board">';
        foreach ($standings as $team) {
            $mine = in_array($me, array_column($team['members'], 'user_id'), true);
            $html .= '<li class="' . ($team['rank'] <= 3 && $team['points'] > 0 ? 'top top-' . $team['rank'] : '') . ($mine ? ' me' : '') . '">'
                   . '<span class="lb-rank">' . $team['rank'] . '</span>'
                   . '<span class="lb-who">' . self::h($team['name']) . ($mine ? ' <i>(your team)</i>' : '')
                   . '<small>' . self::countLabel(count($team['members']), 'person') . ' · ' . self::countLabel($team['solved'], 'puzzle') . ' solved</small>';
            if ($team['members'] !== []) {
                $html .= '<span class="team-members">';
                foreach ($team['members'] as $m) {
                    $html .= '<span class="team-member' . ($m['user_id'] === $me ? ' you' : '') . '">' . Avatars::svg($m['avatar'], 26, $m['first_name'])
                           . self::h($m['first_name']) . ' <b>' . $m['points'] . '</b></span>';
                }
                $html .= '</span>';
            }
            $html .= '</span>'
                   . '<span class="lb-points"><b>' . $team['points'] . '</b> ' . ($team['points'] === 1 ? 'point' : 'points') . '</span>'
                   . '</li>';
        }
        return $html . '</ol><p class="small">A team\'s points are its members\' points added together.</p>' . self::pointsRulesHtml();
    }

    /** A leaderboard on the main site, outside any child's site. $boardHtml is one of the two boards above. */
    public static function leaderboardPage(string $boardHtml, string $title = 'Leaderboard'): void {
        $appTitle = Settings::siteTitle();
        echo self::headHtml($title . ' · ' . $appTitle);
        echo '<header class="site-header"><a class="brand" href="/"><b aria-hidden="true">✦</b> ' . self::h($appTitle) . '</a>'
           . '<nav class="site-nav"><a href="/">All the sites</a>' . self::writeMeAPuzzleLinkHtml() . '</nav></header>';
        echo '<main class="site-main">' . $boardHtml . '</main>';
        echo '<footer class="site-footer"><span>' . self::h($appTitle) . '</span><span class="site-footer-links"><a href="/logout.php">Log out</a></span></footer>';
        echo ApplicationUI::jsScript('/main.js') . '</body></html>';
    }

    /**
     * The main site's front page: a link to every public site.
     * @param array $sites rows from SiteManagement::listPublicSitesForDirectory()
     */
    public static function directoryPage(array $sites): void {
        $appTitle = Settings::siteTitle();
        echo self::headHtml($appTitle);
        echo '<header class="site-header"><a class="brand" href="/"><b aria-hidden="true">✦</b> ' . self::h($appTitle) . '</a>'
           . '<nav class="site-nav"><a href="/leaderboard/">Leaderboard</a>' . self::writeMeAPuzzleLinkHtml() . '</nav></header>';
        echo '<main class="site-main">';
        echo '<h1>' . self::h($appTitle) . '</h1>';
        echo '<p>Puzzles written by kids, for anyone who enjoys figuring things out. Pick a site, grab a pencil and some scrap paper, and try one.</p>';
        if ($sites === []) {
            echo '<p class="empty">The first puzzles are on their way.</p>';
        } else {
            $grades = UserManagement::gradesByUser();
            echo '<ul class="site-list">';
            foreach ($sites as $s) {
                $by = trim((string)($s['first_name'] ?? ''));
                $count = (int)$s['published_count'];
                $trophies = (int)($s['trophy_count'] ?? 0);
                $grade = UserManagement::gradeLabel($grades[(int)$s['user_id']] ?? UserManagement::DEFAULT_GRADE);
                echo '<li class="site-card">' . Avatars::svg((string)($s['avatar'] ?? ''), 64, $by)
                   . '<p><a class="site-name" href="' . self::h(SiteResolver::publicHomeUrl($s)) . '">' . self::h($s['title']) . '</a><br>'
                   . '<span class="site-by">' . ($by !== '' ? 'by ' . self::h($by) . ' · ' : '') . self::h($grade) . ' · '
                   . ($count > 0 ? self::countLabel($count, 'puzzle') : 'no puzzles yet')
                   . ($trophies > 0 ? ' · ' . self::countLabel($trophies, 'trophy') : '') . '</span>'
                   . (trim((string)$s['tagline']) !== '' ? '<br>' . self::h($s['tagline']) : '')
                   . '</p></li>';
            }
            echo '</ul>';
        }
        echo '</main>';
        echo '<footer class="site-footer"><span>' . self::h($appTitle) . '</span><span class="site-footer-links">';
        if (current_user()) {
            echo '<a href="/manage/">Manage</a><a href="/logout.php">Log out</a>';
        } else {
            echo '<a href="/login.php">Log in</a>';
        }
        echo '</span></footer></body></html>';
    }

    /** A complete, styled "not found" page (also used for private sites). */
    public static function notFoundPage(?array $site, string $basePath, string $message): void {
        http_response_code(404);
        $title = $site ? (string)$site['title'] : Settings::siteTitle();
        echo self::headHtml('Not found · ' . $title, $site ? '<style>' . self::accentStyle($site) . '</style>' : '');
        echo '<main class="site-main not-found">';
        echo '<p class="not-found-code">404</p><h1>' . self::h($message) . '</h1>';
        echo '<p><a href="' . self::h($site ? SiteResolver::homeUrl($basePath) : SiteResolver::directoryUrl()) . '">' . ($site ? 'Back to ' . self::h($title) : 'See all the puzzle sites') . '</a></p>';
        echo '</main></body></html>';
    }
}
