<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/SiteManagement.php';
require_once __DIR__ . '/Slugger.php';

/**
 * Decides which child's public site a request is for, and builds that site's
 * public URLs. Three ways in:
 *
 *   - subdomain    : eve.scarsdalemath.com/...        (derived from sites.slug)
 *   - path form    : scarsdalemath.com/eve/...        (the main host)
 *   - custom domain: puzzles.example.org/...          (sites.domain)
 *
 * A hostname that is a site's subdomain or custom domain serves that site at
 * /. Every other hostname (the main host, localhost, a name nobody has
 * claimed) behaves as the main host: the first path segment names the site,
 * and an empty path is the directory of all sites.
 *
 * The result is a "resolved site" array used by every public page:
 *   ['site' => row|null, 'base_path' => '' | '/{slug}', 'is_custom_domain' => bool,
 *    'is_subdomain' => bool, 'path' => string]
 * where is_custom_domain means "this site is served at / on the request's
 * hostname" (its subdomain or its custom domain), is_subdomain says which of
 * the two, and 'path' is what is left of the request path inside the site
 * ("puzzles/the-ribbon-loop").
 *
 * The request's hostname comes from request_host() (config.php), which honours
 * the X-Forwarded-Host set by the subdomain Worker when its secret matches.
 * Requests for a subdomain are always answered; SITE_SUBDOMAINS only decides
 * whether the app's own links and canonical addresses use the subdomains, so
 * it can stay off until the Worker is in place.
 *
 * resolve() takes the lookups as callables so the routing rules are unit
 * testable without a database.
 */
final class SiteResolver {

    public static function mainHost(): string {
        return defined('MAIN_HOST') ? strtolower(trim((string)MAIN_HOST)) : '';
    }

    /** True when {slug}.$mainHost can exist at all: a real main host is configured. */
    private static function mainHostSupportsSubdomains(string $mainHost): bool {
        return $mainHost !== '' && $mainHost !== 'localhost' && $mainHost !== '127.0.0.1';
    }

    /** True when the app links to sites at {slug}.MAIN_HOST (config: SITE_SUBDOMAINS). */
    public static function subdomainsEnabled(): bool {
        return defined('SITE_SUBDOMAINS') && SITE_SUBDOMAINS && self::mainHostSupportsSubdomains(self::mainHost());
    }

    /** "Puzzles.Example.org:8080" -> "puzzles.example.org" */
    public static function normalizeHost(string $host): string {
        $h = strtolower(trim($host));
        return explode(':', $h, 2)[0];
    }

    /**
     * The slug a hostname of the form {slug}.{mainHost} names, or null when the
     * host is anything else (the main host itself, www., a deeper label, an
     * unrelated domain, or a label that is not a valid slug).
     */
    public static function subdomainSlug(string $host, string $mainHost): ?string {
        $h = self::normalizeHost($host);
        $main = strtolower(trim($mainHost));
        if (!self::mainHostSupportsSubdomains($main)) {
            return null;
        }
        $suffix = '.' . $main;
        if (strlen($h) <= strlen($suffix) || substr($h, -strlen($suffix)) !== $suffix) {
            return null;
        }
        $label = substr($h, 0, -strlen($suffix));
        if ($label === 'www' || strpos($label, '.') !== false || !Slugger::isValid($label)) {
            return null;
        }
        return $label;
    }

    /**
     * "{slug}.{mainHost}" for a site row, or '' when subdomains are not in use.
     * $mainHost and $enabled default to the configuration; tests pass them.
     */
    public static function subdomainHostFor(array $site, ?string $mainHost = null, ?bool $enabled = null): string {
        $main = strtolower(trim($mainHost ?? self::mainHost()));
        $enabled = $enabled ?? self::subdomainsEnabled();
        if (!$enabled || !self::mainHostSupportsSubdomains($main)) {
            return '';
        }
        return strtolower((string)$site['slug']) . '.' . $main;
    }

    /**
     * @param string $path the request path below the web root ("eve/puzzles/x/")
     * @param callable(string):?array $findBySlug
     * @param callable(string):?array $findByDomain
     * @param ?string $mainHost defaults to MAIN_HOST; tests pass it explicitly
     * @return array{site:?array,base_path:string,is_custom_domain:bool,is_subdomain:bool,path:string}
     */
    public static function resolve(string $host, string $path, callable $findBySlug, callable $findByDomain, ?string $mainHost = null): array {
        $path = trim($path, '/');
        $main = strtolower(trim($mainHost ?? self::mainHost()));
        $h = self::normalizeHost($host);

        if ($h !== '' && $h !== $main && $h !== 'www.' . $main) {
            $subSlug = self::subdomainSlug($h, $main);
            if ($subSlug !== null) {
                // {slug}.scarsdalemath.com: derived from the slug, nothing to configure.
                $site = $findBySlug($subSlug);
                if ($site !== null) {
                    return ['site' => $site, 'base_path' => '', 'is_custom_domain' => true, 'is_subdomain' => true, 'path' => $path];
                }
            } else {
                // A host's "Add WWW" option can serve the site as www.<domain>;
                // treat that as the same site.
                $site = $findByDomain($h);
                if ($site === null && strpos($h, 'www.') === 0) {
                    $site = $findByDomain(substr($h, 4));
                }
                if ($site !== null) {
                    return ['site' => $site, 'base_path' => '', 'is_custom_domain' => true, 'is_subdomain' => false, 'path' => $path];
                }
            }
        }

        $segments = explode('/', $path, 2);
        $slug = strtolower($segments[0]);
        $site = Slugger::isValid($slug) ? $findBySlug($slug) : null;
        if ($site === null) {
            return ['site' => null, 'base_path' => '', 'is_custom_domain' => false, 'is_subdomain' => false, 'path' => $path];
        }
        return ['site' => $site, 'base_path' => '/' . $site['slug'], 'is_custom_domain' => false, 'is_subdomain' => false, 'path' => trim($segments[1] ?? '', '/')];
    }

    /** Resolve from the live request: the hostname and ?path= (set by the rewrite). */
    public static function resolveFromRequest(): array {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $cached = self::resolve(
            request_host(),
            (string)($_GET['path'] ?? ''),
            [SiteManagement::class, 'findBySlug'],
            [SiteManagement::class, 'findByDomain']
        );
        return $cached;
    }

    /** True when the current request's host is the site's own subdomain or custom domain. */
    public static function requestIsOnDomainOf(array $site): bool {
        $h = request_host();
        $main = self::mainHost();
        if (self::subdomainSlug($h, $main) === strtolower((string)$site['slug'])) {
            return true;
        }
        $domain = (string)($site['domain'] ?? '');
        return $domain !== '' && ($h === $domain || $h === 'www.' . $domain);
    }

    /**
     * Prefix for a site's URLs as seen from the current request:
     *   - '' on the site's own subdomain or custom domain;
     *   - 'https://{slug}.MAIN_HOST' from anywhere else, once subdomains are in
     *     use (the login cookie is shared with the subdomains, so a signed-in
     *     owner stays signed in, which a custom domain could not promise);
     *   - otherwise '/{slug}', made absolute on some other site's custom
     *     domain, where '/{slug}' would be read as a page of that other site.
     */
    public static function basePathFor(array $site): string {
        if (self::requestIsOnDomainOf($site)) {
            return '';
        }
        $main = self::mainHost();
        $onRealHost = PHP_SAPI !== 'cli' && $main !== ''
            && (request_host() === $main || request_host() === 'www.' . $main || self::resolveFromRequest()['is_custom_domain']);
        if ($onRealHost) {
            $sub = self::subdomainHostFor($site);
            if ($sub !== '') {
                return 'https://' . $sub;
            }
            if (self::resolveFromRequest()['is_custom_domain']) {
                return 'https://' . $main . '/' . $site['slug'];
            }
        }
        return '/' . $site['slug'];
    }

    /** The site's homepage as a URL usable from the current host. */
    public static function publicHomeUrl(array $site): string {
        return self::basePathFor($site) . '/';
    }

    /** The directory of all sites, as a URL usable from the current host. */
    public static function directoryUrl(): string {
        $onSitesOwnHost = PHP_SAPI !== 'cli' && self::resolveFromRequest()['is_custom_domain'];
        return $onSitesOwnHost && self::mainHost() !== '' ? 'https://' . self::mainHost() . '/' : '/';
    }

    /**
     * The site's canonical absolute homepage: its custom domain when set, else
     * its subdomain when those are in use, else the path form on the main site.
     */
    public static function canonicalHomeUrl(array $site): string {
        $domain = (string)($site['domain'] ?? '');
        if ($domain !== '') {
            return 'https://' . $domain . '/';
        }
        $sub = self::subdomainHostFor($site);
        if ($sub !== '') {
            return 'https://' . $sub . '/';
        }
        require_once __DIR__ . '/../settings.php';
        return Settings::siteBaseUrl() . '/' . $site['slug'] . '/';
    }

    // ---- URLs inside a site ($basePath as basePathFor() gives it) -------------------

    public static function homeUrl(string $basePath): string {
        return $basePath . '/';
    }

    public static function archiveUrl(string $basePath): string {
        return $basePath . '/puzzles/';
    }

    public static function puzzleUrl(string $basePath, string $puzzleSlug): string {
        return $basePath . '/puzzles/' . rawurlencode($puzzleSlug) . '/';
    }

    public static function aboutUrl(string $basePath): string {
        return $basePath . '/about/';
    }

    /** The leaderboard: one board for all the sites, shown inside whichever site you are on. */
    public static function leaderboardUrl(string $basePath): string {
        return $basePath . '/leaderboard/';
    }

    public static function teamLeaderboardUrl(string $basePath): string {
        return $basePath . '/leaderboard/teams/';
    }

    public static function feedUrl(string $basePath): string {
        return $basePath . '/rss.xml';
    }

    /**
     * Which page of a site a site-relative path names:
     *   ''                -> ['page' => 'home']
     *   'puzzles'         -> ['page' => 'archive']
     *   'puzzles/{slug}'  -> ['page' => 'puzzle', 'slug' => ...]
     *   'about'           -> ['page' => 'about']
     *   'rss.xml'         -> ['page' => 'feed']
     *   'leaderboard'     -> ['page' => 'leaderboard']  (the same board on every site)
     *   'leaderboard/teams' -> ['page' => 'team_leaderboard']
     * Null for anything else, so the router can 404.
     *
     * @return ?array{page:string,slug?:string}
     */
    public static function parseSitePath(string $path): ?array {
        $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn($s) => $s !== ''));
        switch (count($segments)) {
            case 0:
                return ['page' => 'home'];
            case 1:
                $pages = ['puzzles' => 'archive', 'about' => 'about', 'rss.xml' => 'feed', 'leaderboard' => 'leaderboard'];
                return isset($pages[$segments[0]]) ? ['page' => $pages[$segments[0]]] : null;
            case 2:
                if ($segments[0] === 'puzzles' && Slugger::isValid($segments[1])) {
                    return ['page' => 'puzzle', 'slug' => $segments[1]];
                }
                if ($segments[0] === 'leaderboard' && $segments[1] === 'teams') {
                    return ['page' => 'team_leaderboard'];
                }
                return null;
            default:
                return null;
        }
    }
}
