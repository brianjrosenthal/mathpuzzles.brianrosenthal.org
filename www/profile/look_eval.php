<?php
// Saves the signed-in user's picture and their site's colours (POST from
// profile/look.php), then goes to their site so they see the result.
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
    UserManagement::setAvatar($ctx, (int)$me['id'], (string)($_POST['avatar'] ?? ''));
    if ($site !== null && isset($_POST['accent_color'])) {
        SiteManagement::updateSiteContent($ctx, (int)$site['id'], ['accent_color' => (string)$_POST['accent_color']]);
    }
} catch (Throwable $e) {
    $_SESSION['look_error'] = $e->getMessage();
    header('Location: /profile/look.php' . ($welcome ? '?welcome=1' : ''));
    exit;
}

if ($site !== null) {
    header('Location: ' . SiteResolver::publicHomeUrl($site));
} else {
    $_SESSION['look_success'] = 'Saved.';
    header('Location: /profile/look.php');
}
exit;
