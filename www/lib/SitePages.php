<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/UserManagement.php';
require_once __DIR__ . '/ContentAccess.php';
require_once __DIR__ . '/SiteResolver.php';
require_once __DIR__ . '/SiteUI.php';
require_once __DIR__ . '/PuzzleManagement.php';
require_once __DIR__ . '/PuzzleGenerationManagement.php';
require_once __DIR__ . '/PuzzleAnswerManagement.php';
require_once __DIR__ . '/TrophyManagement.php';
require_once __DIR__ . '/LeaderboardManagement.php';
require_once __DIR__ . '/TeamManagement.php';

/**
 * Renders the public pages of a child's site from a resolved site
 * (SiteResolver): the homepage with the newest puzzle, the list of all
 * puzzles by topic, one puzzle, the About page and the RSS feed. With no site
 * resolved it renders the main host's pages instead: the directory of sites
 * at /, a 404 anywhere else. Called by public_site.php and index.php.
 *
 * Visibility: a site's pages (the feed included) need a signed-in user, any
 * user. Drafts are shown only to the owner (or an admin), with a Draft badge,
 * plus an owner bar whose actions are specific
 * to the page being viewed.
 */
final class SitePages {

    /** How many earlier puzzles the homepage lists under the newest one. */
    private const HOME_EARLIER_COUNT = 6;

    public static function render(array $resolved): void {
        $site = $resolved['site'];
        $basePath = (string)$resolved['base_path'];
        if ($site === null) {
            if ((string)$resolved['path'] === '') {
                SiteUI::directoryPage(SiteManagement::listPublicSitesForDirectory());
            } elseif (in_array(trim((string)$resolved['path'], '/'), ['leaderboard', 'leaderboard/teams'], true)) {
                // The same boards as on every site; like the sites, for signed-in people only.
                if (!current_user()) {
                    header('Location: /login.php?next=' . urlencode('/' . trim((string)$resolved['path'], '/') . '/'));
                    return;
                }
                $teams = trim((string)$resolved['path'], '/') === 'leaderboard/teams';
                SiteUI::leaderboardPage($teams ? self::teamBoardHtml('') : SiteUI::leaderboardHtml(LeaderboardManagement::standings(), ''), $teams ? 'Team leaderboard' : 'Leaderboard');
            } else {
                SiteUI::notFoundPage(null, '', 'There is no page here.');
            }
            return;
        }

        // A child's site is only for people with an account: everyone else is
        // sent to sign in (and then lands on their own site: login_eval.php). (The
        // directory on the main host stays open.) current_user() may sign the
        // visitor in from the remember cookie.
        if (!current_user()) {
            header('Location: /login.php?next=' . urlencode((string)($_SERVER['REQUEST_URI'] ?? '/')));
            return;
        }
        // Whichever way they came in (a remembered sign-in skips the login
        // form), nobody looks around before they have chosen their picture.
        if ((string)(current_user()['avatar'] ?? '') === '') {
            header('Location: /profile/look.php?welcome=1');
            return;
        }
        $ctx = UserContext::getLoggedInUserContext();
        $canEdit = ContentAccess::canEdit($ctx, (int)$site['user_id']);

        if (empty($site['is_public']) && !$canEdit) {
            SiteUI::notFoundPage(null, '', 'This site is not public yet.');
            return;
        }

        $route = SiteResolver::parseSitePath((string)$resolved['path']);
        if ($route === null) {
            SiteUI::notFoundPage($site, $basePath, 'That page does not exist.');
            return;
        }

        $view = [
            'site' => $site,
            'base' => $basePath,
            'can_edit' => $canEdit,
            'owner' => UserManagement::findById((int)$site['user_id']),
            // A custom domain is the child's own place: no link back to the directory.
            'directory_url' => empty($resolved['is_custom_domain']) || !empty($resolved['is_subdomain']) ? SiteResolver::directoryUrl() : null,
            'canonical' => rtrim(SiteResolver::canonicalHomeUrl($site), '/'),
            // Which puzzles the signed-in reader has already solved: id => true.
            'solved' => PuzzleAnswerManagement::solvedPuzzleIds($ctx->id),
        ];

        switch ($route['page']) {
            case 'home':
                self::home($view);
                return;
            case 'archive':
                self::archive($view);
                return;
            case 'about':
                self::about($view);
                return;
            case 'feed':
                self::feed($view);
                return;
            case 'leaderboard':
                self::open($view, 'Leaderboard', '/leaderboard/', []);
                echo SiteUI::leaderboardHtml(LeaderboardManagement::standings(), $basePath);
                self::close($view);
                return;
            case 'team_leaderboard':
                self::open($view, 'Team leaderboard', '/leaderboard/teams/', []);
                echo self::teamBoardHtml($basePath);
                self::close($view);
                return;
            case 'puzzle':
                $puzzle = PuzzleManagement::findBySlug((int)$site['user_id'], (string)$route['slug']);
                if ($puzzle === null || (!$canEdit && empty($puzzle['is_published']))) {
                    SiteUI::notFoundPage($site, $basePath, 'That puzzle does not exist.');
                    return;
                }
                self::puzzle($view, $puzzle);
                return;
        }
    }

    private static function h($s): string {
        return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
    }

    private static function open(array $view, string $title, string $pathInSite, array $ownerActions): void {
        SiteUI::headerHtml($view['site'], $view['base'], $view['can_edit'], $title, $view['canonical'] . $pathInSite, $ownerActions);
    }

    private static function close(array $view): void {
        SiteUI::footerHtml($view['site'], $view['base'], $view['owner'], $view['can_edit'], $view['directory_url']);
    }

    /** The team board, or a plain note when there are no teams (or no teams tables) yet. */
    private static function teamBoardHtml(string $basePath): string {
        return SiteUI::teamLeaderboardHtml(TeamManagement::hasTeams() ? TeamManagement::standings() : [], $basePath);
    }

    /** What the "Your answer" box needs for one puzzle, or null when it has no answer to check. */
    private static function answering(array $view, array $puzzle): ?array {
        if (!PuzzleAnswerManagement::canBeAnswered($puzzle)) {
            return null;
        }
        $solved = isset($view['solved'][(int)$puzzle['id']]);
        return [
            'solved' => $solved,
            'can_edit' => $view['can_edit'],
            'solvers' => PuzzleAnswerManagement::solverCount((int)$puzzle['id']),
            // Other people's explanations would give the answer away, so only
            // someone who has solved it (or owns it) gets to read them.
            'explanations' => $solved || $view['can_edit'] ? PuzzleAnswerManagement::explanationsFor((int)$puzzle['id']) : null,
        ];
    }

    /**
     * What a site with no published puzzle says. Nothing is being written
     * behind the scenes, so it does not pretend one is coming: the owner is
     * shown how to make the first one, everyone else that there are none yet.
     */
    private static function noPuzzlesYetHtml(array $view, string $here): string {
        $userId = (int)$view['site']['user_id'];
        $mine = $userId === (int)(current_user()['id'] ?? -1);
        if (!$view['can_edit']) {
            return '<p class="empty">No puzzles here yet. Come back soon.</p>';
        }
        $html = '<p>' . ($mine ? 'You have not posted a puzzle yet.' : 'There are no puzzles on this site yet.') . ' Get your first one:</p><p class="first-puzzle-actions">';
        if (PuzzleGenerationManagement::isEnabled()) {
            $html .= '<a class="big-button" href="/manage/?user_id=' . $userId . '#write-me-a-puzzle">✦ Write me a puzzle</a>';
        }
        $html .= '</p>';
        return $html;
    }

    // ---- pages ------------------------------------------------------------

    /** The newest published puzzle in full, then links to the ones before it. */
    private static function home(array $view): void {
        $site = $view['site'];
        $here = SiteResolver::homeUrl($view['base']);
        // "Write me a puzzle" is in the header of every page (SiteUI::headerHtml).
        $actions = $view['can_edit'] ? [
            ['label' => 'Site settings', 'url' => '/manage/site_settings.php?site_id=' . (int)$site['id'] . '&next=' . urlencode($here)],
        ] : [];
        self::open($view, '', '/', $actions);

        $all = PuzzleManagement::listForUser((int)$site['user_id'], $view['can_edit']);
        $drafts = array_values(array_filter($all, static fn(array $p): bool => empty($p['is_published'])));
        $published = array_values(array_filter($all, static fn(array $p): bool => !empty($p['is_published'])));

        if ($published === []) {
            echo '<h1>' . self::h($site['title']) . '</h1>';
            if (trim((string)$site['tagline']) !== '') {
                echo '<p class="tagline">' . self::h($site['tagline']) . '</p>';
            }
            echo self::noPuzzlesYetHtml($view, $here);
        } else {
            echo SiteUI::puzzleArticleHtml($published[0], self::answering($view, $published[0]));
        }

        echo '<section class="archive">';
        if ($drafts !== []) {
            echo '<h2>Your drafts</h2>' . SiteUI::puzzleListHtml($drafts, $view['base'], $view['solved']);
        }
        $earlier = array_slice($published, 1, self::HOME_EARLIER_COUNT);
        if ($earlier !== []) {
            echo '<h2>Earlier puzzles</h2>' . SiteUI::puzzleListHtml($earlier, $view['base'], $view['solved']);
        }
        if ($published !== []) {
            echo '<a href="' . self::h(SiteResolver::archiveUrl($view['base'])) . '">All puzzles</a>';
        }
        echo '</section>';

        $ownerName = trim((string)($view['owner']['first_name'] ?? ''));
        $mine = (int)($view['owner']['id'] ?? 0) === (int)(current_user()['id'] ?? -1);
        echo SiteUI::trophyShelfHtml(TrophyManagement::shelfFor((int)$site['user_id']),
            $mine ? 'My trophies' : ($ownerName !== '' ? $ownerName . "'s trophies" : 'Trophies'));

        self::close($view);
    }

    /** Every puzzle, grouped by topic. */
    private static function archive(array $view): void {
        $here = SiteResolver::archiveUrl($view['base']);
        self::open($view, 'All puzzles', '/puzzles/', []);

        echo '<h1>All puzzles</h1>';
        $all = PuzzleManagement::listForUser((int)$view['site']['user_id'], $view['can_edit']);
        if ($all === []) {
            echo self::noPuzzlesYetHtml($view, $here);
            self::close($view);
            return;
        }

        // ?level=easy|medium|hard shows only that level; anything else shows all.
        $levels = array_map('strtolower', PuzzleManagement::DIFFICULTY_LABELS);      // 1 => 'easy', ...
        $wanted = array_search(strtolower(trim((string)($_GET['level'] ?? ''))), $levels, true);
        $counts = array_count_values(array_map(static fn(array $p): int => (int)$p['difficulty'], $all));
        echo '<nav class="lb-tabs level-filter" aria-label="Show puzzles by level">'
           . '<a href="' . self::h($here) . '"' . ($wanted === false ? ' aria-current="page"' : '') . '>All <span>' . count($all) . '</span></a>';
        foreach (PuzzleManagement::DIFFICULTY_LABELS as $stars => $label) {
            echo '<a href="' . self::h($here . '?level=' . $levels[$stars]) . '"' . ($wanted === $stars ? ' aria-current="page"' : '') . '>'
               . self::h($label) . ' <span>' . (int)($counts[$stars] ?? 0) . '</span></a>';
        }
        echo '</nav>';

        $puzzles = $wanted === false ? $all : array_values(array_filter($all, static fn(array $p): bool => (int)$p['difficulty'] === $wanted));
        if ($puzzles === []) {
            echo '<p class="empty">No ' . self::h($levels[$wanted]) . ' puzzles here yet.</p>';
        }
        foreach (PuzzleManagement::groupByTopic($puzzles) as $topic => $group) {
            echo '<section><h2 class="topic-heading">' . self::h($topic === '' ? 'More puzzles' : $topic) . '</h2>'
               . SiteUI::puzzleListHtml($group, $view['base'], $view['solved']) . '</section>';
        }

        self::close($view);
    }

    private static function puzzle(array $view, array $puzzle): void {
        $id = (int)$puzzle['id'];
        $here = SiteResolver::puzzleUrl($view['base'], (string)$puzzle['slug']);
        $published = !empty($puzzle['is_published']);
        // The owner can take a puzzle down or delete it; only an admin can rewrite it.
        $actions = $view['can_edit'] ? array_merge(
            PuzzleManagement::canRewrite(UserContext::getLoggedInUserContext())
                ? [['label' => 'Edit', 'url' => '/manage/puzzle_edit.php?id=' . $id . '&next=' . urlencode($here)]] : [], [
            ['label' => $published ? 'Unpublish' : 'Publish', 'method' => 'post', 'url' => '/manage/puzzle_publish_eval.php',
             'fields' => ['id' => $id, 'publish' => $published ? 0 : 1, 'next' => $here]],
            ['label' => 'Delete', 'method' => 'post', 'url' => '/manage/puzzle_delete_eval.php', 'danger' => true,
             'fields' => ['id' => $id, 'next' => SiteResolver::homeUrl($view['base'])],
             'confirm' => 'Delete the puzzle "' . $puzzle['title'] . '"? This cannot be undone.'],
        ]) : [];
        self::open($view, (string)$puzzle['title'], '/puzzles/' . rawurlencode((string)$puzzle['slug']) . '/', $actions);

        echo SiteUI::puzzleArticleHtml($puzzle, self::answering($view, $puzzle));
        if (!empty($puzzle['is_published'])) {
            echo SiteUI::anotherLikeThisHtml($puzzle);
        }
        // Visitors move between published puzzles only; a draft has no neighbours.
        $neighbors = $published ? PuzzleManagement::neighbors($puzzle, false) : ['older' => null, 'newer' => null];
        echo SiteUI::olderNewerHtml($neighbors['older'], $neighbors['newer'], $view['base']);

        self::close($view);
    }

    private static function about(array $view): void {
        $site = $view['site'];
        $here = SiteResolver::aboutUrl($view['base']);
        $actions = $view['can_edit'] ? [
            ['label' => 'Edit this page', 'url' => '/manage/site_settings.php?site_id=' . (int)$site['id'] . '&next=' . urlencode($here) . '#md_about_markdown'],
        ] : [];
        self::open($view, 'About', '/about/', $actions);

        echo '<h1>About ' . self::h($site['title']) . '</h1>';
        if (trim((string)$site['tagline']) !== '') {
            echo '<p class="tagline">' . self::h($site['tagline']) . '</p>';
        }
        $about = SiteUI::proseHtml((string)$site['about_markdown']);
        echo $about !== '' ? $about : '<p class="empty">Nothing here yet.</p>';
        echo '<h2>How the stars work</h2><p>';
        foreach (PuzzleManagement::DIFFICULTY_LABELS as $stars => $label) {
            echo SiteUI::starsHtml($stars) . ' ' . self::h($label) . '<br>';
        }
        echo '</p>';

        self::close($view);
    }

    /** RSS 2.0 of the published puzzles, with absolute links at the canonical address. */
    private static function feed(array $view): void {
        $site = $view['site'];
        $x = static fn($s): string => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $owner = trim((string)($view['owner']['first_name'] ?? ''));
        $description = trim((string)$site['tagline']) !== '' ? (string)$site['tagline'] : 'Math puzzles' . ($owner !== '' ? ' by ' . $owner : '');

        header('Content-Type: application/rss+xml; charset=UTF-8');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        echo '<rss version="2.0"><channel><title>' . $x($site['title']) . '</title><description>' . $x($description) . '</description>'
           . '<link>' . $x($view['canonical'] . '/') . '</link>';
        foreach (PuzzleManagement::listForUser((int)$site['user_id'], false) as $p) {
            $url = $view['canonical'] . SiteResolver::puzzleUrl('', (string)$p['slug']);
            echo '<item><title>' . $x($p['title']) . '</title><description>' . $x(SiteUI::teaserOf($p)) . '</description>'
               . '<link>' . $x($url) . '</link><guid>' . $x($url) . '</guid>'
               . '<pubDate>' . $x(date(DATE_RSS, strtotime((string)$p['published_at']))) . '</pubDate></item>';
        }
        echo '</channel></rss>';
    }
}
