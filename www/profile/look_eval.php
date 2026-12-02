<?php
// Saves the signed-in user's picture and their site's colours (POST from
// profile/look.php), creating their site if they have none, then goes to the
// site so they see the result.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ManageUI.php';
Application::init();
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /profile/look.php');
    exit;
}
require_csrf();

$ctx = UserContext::getLoggedInUserContext();
$me = current_user();
$site = SiteManagement::findByUserId((int)$me['id']);
$welcome = !empty($_POST['welcome']);

try {
    $scheme = (string)($_POST['accent_color'] ?? SiteManagement::DEFAULT_ACCENT);
    if (!isset(SiteManagement::ACCENTS[$scheme])) {
        throw new InvalidArgumentException('Pick one of the colour schemes.');
    }
    UserManagement::setAvatar($ctx, (int)$me['id'], (string)($_POST['avatar'] ?? ''));
    // Everyone who has chosen a look has a site to wear it: make one for
    // someone who has none yet, named after them like any other.
    if ($site === null) {
        $siteId = SiteManagement::createForUser($ctx, (int)$me['id'], (string)$me['first_name'], SiteManagement::defaultTitleFor((string)$me['first_name']));
        $site = SiteManagement::findById($siteId);
    }
    SiteManagement::updateSiteContent($ctx, (int)$site['id'], ['accent_color' => $scheme]);
} catch (Throwable $e) {
    $_SESSION['look_error'] = $e->getMessage();
    header('Location: /profile/look.php' . ($welcome ? '?welcome=1' : ''));
    exit;
}

header('Location: ' . SiteResolver::publicHomeUrl($site));
exit;
