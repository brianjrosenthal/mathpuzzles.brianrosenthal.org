<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/ApplicationUI.php';
require_once __DIR__ . '/SiteManagement.php';
require_once __DIR__ . '/SiteResolver.php';
require_once __DIR__ . '/MarkdownRenderer.php';
require_once __DIR__ . '/PuzzleManagement.php';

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

    /** Inline CSS variable for the site's accent colour (light and dark theme). */
    public static function accentStyle(array $site): string {
        $accent = SiteManagement::ACCENTS[$site['accent_color']] ?? SiteManagement::ACCENTS[SiteManagement::DEFAULT_ACCENT];
        return ':root{--accent:light-dark(' . $accent['color'] . ',' . $accent['night'] . ');}';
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

        echo '<header class="site-header">';
        echo '<a class="brand" href="' . self::h(SiteResolver::homeUrl($basePath)) . '"><b aria-hidden="true">✦</b> ' . self::h($siteTitle) . '</a>';
        echo '<nav class="site-nav">'
           . '<a href="' . self::h(SiteResolver::archiveUrl($basePath)) . '">All puzzles</a>'
           . '<a href="' . self::h(SiteResolver::aboutUrl($basePath)) . '">About</a>'
           . '</nav>';
        echo '</header>';
        echo '<main class="site-main">';
        if (empty($site['is_public'])) {
            echo '<p class="notice">This site is not public yet. Only you and the admins can see it.</p>';
        }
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
     * A whole puzzle: topics and stars, title, the question, then the hint
     * and solution folded away and the "go further" follow-up. Parts the
     * author left empty are skipped.
     */
    public static function puzzleArticleHtml(array $puzzle): string {
        $topics = PuzzleManagement::topicsOf($puzzle);
        $html = '<article class="puzzle">';
        $html .= '<div class="meta">' . self::h(implode(' · ', $topics)) . self::starsHtml((int)$puzzle['difficulty']) . '</div>';
        $html .= '<h1>' . self::h($puzzle['title'])
               . (empty($puzzle['is_published']) ? ' <span class="badge-draft">Draft</span>' : '') . '</h1>';
        $html .= self::proseHtml((string)$puzzle['question_markdown'], 'puzzle-question');
        foreach (['hint_markdown' => 'Hint', 'solution_markdown' => 'Solution'] as $column => $label) {
            $part = MarkdownRenderer::toHtml((string)$puzzle[$column]);
            if ($part !== '') {
                $html .= '<details><summary>' . $label . '</summary><div class="prose">' . $part . '</div></details>';
            }
        }
        $further = MarkdownRenderer::toHtml((string)$puzzle['further_markdown']);
        if ($further !== '') {
            $html .= '<section><h2>Go further</h2><div class="prose">' . $further . '</div></section>';
        }
        return $html . '</article>';
    }

    /** The one or two sentences shown under a puzzle's title in lists. */
    public static function teaserOf(array $puzzle): string {
        $teaser = trim((string)($puzzle['teaser'] ?? ''));
        return $teaser !== '' ? $teaser : MarkdownRenderer::excerpt((string)$puzzle['question_markdown'], 160);
    }

    /** Puzzles as linked titles with their teasers. Drafts (owner only) get a badge. */
    public static function puzzleListHtml(array $puzzles, string $basePath): string {
        $html = '<div class="puzzle-list">';
        foreach ($puzzles as $p) {
            $html .= '<p><a href="' . self::h(SiteResolver::puzzleUrl($basePath, (string)$p['slug'])) . '">' . self::h($p['title']) . '</a>'
                   . self::starsHtml((int)$p['difficulty'])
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
        return $n . ' ' . $noun . ($n === 1 ? '' : 's');
    }

    /**
     * The main site's front page: a link to every public site.
     * @param array $sites rows from SiteManagement::listPublicSitesForDirectory()
     */
    public static function directoryPage(array $sites): void {
        $appTitle = Settings::siteTitle();
        echo self::headHtml($appTitle);
        echo '<header class="site-header"><a class="brand" href="/"><b aria-hidden="true">✦</b> ' . self::h($appTitle) . '</a></header>';
        echo '<main class="site-main">';
        echo '<h1>' . self::h($appTitle) . '</h1>';
        echo '<p>Puzzles written by kids, for anyone who enjoys figuring things out. Pick a site, grab a pencil and some scrap paper, and try one.</p>';
        if ($sites === []) {
            echo '<p class="empty">The first puzzles are on their way.</p>';
        } else {
            echo '<ul class="site-list">';
            foreach ($sites as $s) {
                $by = trim((string)($s['first_name'] ?? ''));
                $count = (int)$s['published_count'];
                echo '<li><p><a class="site-name" href="' . self::h(SiteResolver::publicHomeUrl($s)) . '"><b aria-hidden="true">✦</b> ' . self::h($s['title']) . '</a><br>'
                   . '<span class="site-by">' . ($by !== '' ? 'by ' . self::h($by) . ' · ' : '')
                   . ($count > 0 ? self::countLabel($count, 'puzzle') : 'first puzzle coming soon') . '</span>'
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
