<?php
// Front door. On a child's custom domain (sites.domain matches the host) this
// is their site's homepage; on the main host it is the directory linking to
// every child's site.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/Application.php';
require_once __DIR__ . '/lib/SiteResolver.php';
require_once __DIR__ . '/lib/SitePages.php';

Application::init();

SitePages::render(SiteResolver::resolveFromRequest());
