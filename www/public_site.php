<?php
// Router for every public page that is not a real file. .htaccess (and the
// dev router) rewrite pretty URLs here with the request path in ?path=:
//   /eve/puzzles/the-ribbon-loop/   on the main host
//   /puzzles/the-ribbon-loop/       on Eve's custom domain
// SiteResolver decides whose site it is; SitePages renders the page.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/Application.php';
require_once __DIR__ . '/lib/SiteResolver.php';
require_once __DIR__ . '/lib/SitePages.php';

Application::init();

SitePages::render(SiteResolver::resolveFromRequest());
