<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/Slugger.php';

/**
 * A child's public puzzle site: branding, About page, the slug (which is both
 * its path on the main host and its subdomain) and the optional custom domain. One row per user. All SQL for the sites table lives
 * here.
 */
final class SiteManagement {

    /**
     * Accent colours a site owner can pick from. Keys are stored in
     * sites.accent_color; SiteUI turns them into the --accent CSS variable
     * ('color' on the light paper theme, 'night' on the dark one).
     * @var array<string,array{label:string,color:string,night:string}>
     */
    public const ACCENTS = [
        'rust'   => ['label' => 'Rust',   'color' => '#A34823', 'night' => '#FFB98B'],
        'blue'   => ['label' => 'Blue',   'color' => '#1D5FD1', 'night' => '#9CC2FF'],
        'purple' => ['label' => 'Purple', 'color' => '#6D3BD1', 'night' => '#C9B1FF'],
        'pink'   => ['label' => 'Pink',   'color' => '#B8336A', 'night' => '#FFA8C9'],
        'teal'   => ['label' => 'Teal',   'color' => '#0B7A75', 'night' => '#7FDCD3'],
        'gold'   => ['label' => 'Gold',   'color' => '#8A6500', 'night' => '#F2C94C'],
        'slate'  => ['label' => 'Slate',  'color' => '#475569', 'night' => '#B6C2D1'],
    ];

    public const DEFAULT_ACCENT = 'rust';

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

    private static function assertAdmin(?UserContext $ctx): void {
        if (!$ctx || !$ctx->admin) {
            throw new RuntimeException('Admins only');
        }
    }

    private static function assertOwnerOrAdmin(?UserContext $ctx, int $ownerUserId): void {
        if (!$ctx) {
            throw new RuntimeException('Login required');
        }
        if (!$ctx->admin && $ctx->id !== $ownerUserId) {
            throw new RuntimeException('You can only change your own site.');
        }
    }

    // ---- lookups ----------------------------------------------------------

    public static function findById(int $id): ?array {
        $st = self::pdo()->prepare('SELECT * FROM sites WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function findByUserId(int $userId): ?array {
        $st = self::pdo()->prepare('SELECT * FROM sites WHERE user_id = ? LIMIT 1');
        $st->execute([$userId]);
        return $st->fetch() ?: null;
    }

    public static function findBySlug(string $slug): ?array {
        $st = self::pdo()->prepare('SELECT * FROM sites WHERE slug = ? LIMIT 1');
        $st->execute([strtolower(trim($slug))]);
        return $st->fetch() ?: null;
    }

    public static function findByDomain(string $domain): ?array {
        $domain = self::normalizeDomain($domain);
        if ($domain === null) {
            return null;
        }
        $st = self::pdo()->prepare('SELECT * FROM sites WHERE domain = ? LIMIT 1');
        $st->execute([$domain]);
        return $st->fetch() ?: null;
    }

    /** Every site with its owner's name, for the admin list and the site switcher. */
    public static function listSites(): array {
        return self::pdo()->query(
            'SELECT s.*, u.first_name, u.last_name, u.email
             FROM sites s JOIN users u ON u.id = s.user_id
             ORDER BY u.first_name, u.last_name'
        )->fetchAll();
    }

    /**
     * Public sites with their owner's first name and published-puzzle count,
     * for the directory on the main site's front page.
     */
    public static function listPublicSitesForDirectory(): array {
        return self::pdo()->query(
            'SELECT s.*, u.first_name,
                    (SELECT COUNT(*) FROM puzzles p WHERE p.user_id = s.user_id AND p.is_published = 1) AS published_count,
                    (SELECT MAX(p.published_at) FROM puzzles p WHERE p.user_id = s.user_id AND p.is_published = 1) AS last_published_at
             FROM sites s JOIN users u ON u.id = s.user_id
             WHERE s.is_public = 1
             ORDER BY u.first_name, s.title'
        )->fetchAll();
    }

    public static function slugExists(string $slug): bool {
        $st = self::pdo()->prepare('SELECT COUNT(*) FROM sites WHERE slug = ?');
        $st->execute([$slug]);
        return (int)$st->fetchColumn() > 0;
    }

    /** "Eve" -> "Eve's Math Puzzles": the title a new site starts with. */
    public static function defaultTitleFor(string $firstName): string {
        $name = trim($firstName);
        if ($name === '') {
            return 'Math Puzzles';
        }
        return $name . (mb_substr($name, -1) === 's' ? "'" : "'s") . ' Math Puzzles';
    }

    // ---- writes -----------------------------------------------------------

    /**
     * Create the site for a user who has none. Admins can do this for anyone;
     * a user can do it for themselves. The slug is derived from $slugHint
     * (normally the first name) and de-duplicated.
     */
    public static function createForUser(?UserContext $ctx, int $userId, string $slugHint, string $title): int {
        self::assertOwnerOrAdmin($ctx, $userId);
        if (self::findByUserId($userId) !== null) {
            throw new RuntimeException('That user already has a site.');
        }
        $title = trim($title);
        if ($title === '') {
            throw new InvalidArgumentException('Site title is required.');
        }

        $base = Slugger::fromText($slugHint);
        if ($base === '' || Slugger::isReserved($base)) {
            $base = 'site-' . $userId;
        }
        $slug = Slugger::makeUnique($base, [self::class, 'slugExists']);

        $about = "These are math puzzles I made. Grab a pencil and some scrap paper, try one, and open the hint if you get stuck.";
        $st = self::pdo()->prepare(
            'INSERT INTO sites (user_id, slug, title, tagline, about_markdown, accent_color)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$userId, $slug, $title, '', $about, self::DEFAULT_ACCENT]);
        $id = (int)self::pdo()->lastInsertId();
        self::log('site.create', ['site_id' => $id, 'user_id' => $userId, 'slug' => $slug]);
        return $id;
    }

    /**
     * Owner-editable fields: title, tagline, about_markdown, accent_color,
     * is_public. Unknown keys are ignored; validation errors throw
     * InvalidArgumentException with a message fit for the form.
     */
    public static function updateSiteContent(?UserContext $ctx, int $siteId, array $fields): void {
        $site = self::findById($siteId);
        if (!$site) {
            throw new RuntimeException('Site not found.');
        }
        self::assertOwnerOrAdmin($ctx, (int)$site['user_id']);

        $title = trim((string)($fields['title'] ?? $site['title']));
        if ($title === '') {
            throw new InvalidArgumentException('Site title is required.');
        }
        if (mb_strlen($title) > 150) {
            throw new InvalidArgumentException('Site title must be 150 characters or fewer.');
        }
        $tagline = trim((string)($fields['tagline'] ?? $site['tagline']));
        if (mb_strlen($tagline) > 255) {
            throw new InvalidArgumentException('Tagline must be 255 characters or fewer.');
        }
        $accent = (string)($fields['accent_color'] ?? $site['accent_color']);
        if (!isset(self::ACCENTS[$accent])) {
            throw new InvalidArgumentException('Unknown accent color.');
        }
        $about = (string)($fields['about_markdown'] ?? $site['about_markdown']);
        $isPublic = array_key_exists('is_public', $fields) ? ((int)(bool)$fields['is_public']) : (int)$site['is_public'];

        $st = self::pdo()->prepare(
            'UPDATE sites SET title = ?, tagline = ?, about_markdown = ?, accent_color = ?, is_public = ?
             WHERE id = ?'
        );
        $st->execute([$title, $tagline, $about, $accent, $isPublic, $siteId]);
        self::log('site.update', ['site_id' => $siteId, 'fields' => array_keys($fields)]);
    }

    /**
     * Admin-only routing fields: the slug (path and subdomain) and the custom domain. The
     * domain is stored as a bare lowercase hostname; '' clears it.
     */
    public static function updateSiteRouting(?UserContext $ctx, int $siteId, string $slug, string $domain): void {
        self::assertAdmin($ctx);
        $site = self::findById($siteId);
        if (!$site) {
            throw new RuntimeException('Site not found.');
        }

        $slug = strtolower(trim($slug));
        if (($problem = Slugger::problemWith($slug)) !== null) {
            throw new InvalidArgumentException($problem);
        }
        if (strlen($slug) > 50) {
            throw new InvalidArgumentException('Site URL name must be 50 characters or fewer.');
        }
        $other = self::findBySlug($slug);
        if ($other && (int)$other['id'] !== $siteId) {
            throw new InvalidArgumentException('Another site already uses the URL name "' . $slug . '".');
        }

        $domainNorm = null;
        if (trim($domain) !== '') {
            $domainNorm = self::normalizeDomain($domain);
            if ($domainNorm === null) {
                throw new InvalidArgumentException('Domain must be a bare hostname like puzzles.example.org.');
            }
            $mainHost = defined('MAIN_HOST') ? strtolower(trim((string)MAIN_HOST)) : '';
            if ($domainNorm === $mainHost || $domainNorm === 'www.' . $mainHost) {
                throw new InvalidArgumentException('That is the main site\'s hostname; a custom domain must be a different one.');
            }
            if ($mainHost !== '' && substr($domainNorm, -strlen('.' . $mainHost)) === '.' . $mainHost) {
                throw new InvalidArgumentException('Addresses ending in .' . $mainHost . ' come from the URL name; change that instead and leave the custom domain for a different domain.');
            }
            $other = self::findByDomain($domainNorm);
            if ($other && (int)$other['id'] !== $siteId) {
                throw new InvalidArgumentException('Another site already uses the domain ' . $domainNorm . '.');
            }
        }

        $st = self::pdo()->prepare('UPDATE sites SET slug = ?, domain = ? WHERE id = ?');
        $st->execute([$slug, $domainNorm, $siteId]);
        self::log('site.update_routing', ['site_id' => $siteId, 'slug' => $slug, 'domain' => $domainNorm]);
    }

    /**
     * "https://Puzzles.Example.org:443/" -> "puzzles.example.org".
     * Returns null when the input is not a plausible hostname.
     */
    public static function normalizeDomain(string $domain): ?string {
        $d = strtolower(trim($domain));
        if ($d === '') {
            return null;
        }
        $d = preg_replace('#^[a-z]+://#', '', $d) ?? $d;
        $d = explode('/', $d, 2)[0];
        $d = explode(':', $d, 2)[0];
        if ($d === '' || strlen($d) > 253) {
            return null;
        }
        if (preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d) !== 1
            && $d !== 'localhost') {
            return null;
        }
        return $d;
    }
}
