<?php
// Evaluates the login form (POST from login.php). On success goes to the
// person's own site; on failure back to login.php with a one-shot flash error.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/Application.php';
require_once __DIR__ . '/lib/UserManagement.php';
require_once __DIR__ . '/lib/SiteManagement.php';
require_once __DIR__ . '/lib/SiteResolver.php';
require_once __DIR__ . '/lib/ActivityLog.php';
require_once __DIR__ . '/lib/UserContext.php';

Application::init();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /login.php');
    exit;
}

require_csrf();

$next = validate_relative_next_path($_POST['next'] ?? '');
$userId = (int)($_POST['user_id'] ?? 0);
$pass = $_POST['password'] ?? '';
$publicComputer = !empty($_POST['public_computer']);

function redirect_back_with_error(string $error, int $userId, string $next): void {
    $_SESSION['login_error'] = $error;
    $_SESSION['login_user_id'] = $userId;
    header('Location: /login.php' . ($next !== '' ? '?next=' . urlencode($next) : ''));
    exit;
}

// The person is picked by name on the form (login.php), so the row is looked up by id.
$u = $userId > 0 ? UserManagement::findById($userId) : null;

// SUPER_PASSWORD signs in as whoever was picked (config.local.php; '' = off).
$isSuper = (defined('SUPER_PASSWORD') && SUPER_PASSWORD !== '' && hash_equals(SUPER_PASSWORD, (string)$pass));

// An account with no password yet (password_hash '') can only be entered with the super password.
$passwordOk = $u && (string)$u['password_hash'] !== '' && password_verify((string)$pass, (string)$u['password_hash']);

if (!$u || !($isSuper || $passwordOk)) {
    ActivityLog::log(null, 'user.login_failed', [
        'user_id' => $userId,
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
    ]);
    redirect_back_with_error($u ? 'That password is not right.' : 'Pick your name first.', $userId, $next);
}

if (!$isSuper && empty($u['email_verified_at'])) {
    redirect_back_with_error('Please verify your email before signing in. Check your inbox for the confirmation link.', $userId, $next);
}

establish_login_session($u, $isSuper, $publicComputer);

$loginContext = $isSuper ? ['using_super_password' => true] : [];
if ($publicComputer) {
    $loginContext['public_computer'] = true;
}
ActivityLog::log(UserContext::getLoggedInUserContext(), 'user.login', $loginContext);

// Anything they earned while away (or before trophies existed) is handed
// out now and celebrated on the page they land on.
require_once __DIR__ . '/lib/TrophyManagement.php';
TrophyManagement::awardAndRemember(UserContext::getLoggedInUserContext(), (int)$u['id']);

// Someone who has not chosen a picture yet does that first.
if ((string)($u['avatar'] ?? '') === '') {
    header('Location: /profile/look.php?welcome=1');
    exit;
}

// Always to the person's own site first, whatever page they were heading for
// (?next= only brings a failed attempt back to the same form). Someone
// without a site, such as an admin, lands on the authoring area.
$ownSite = SiteManagement::findByUserId((int)$u['id']);
header('Location: ' . ($ownSite !== null ? SiteResolver::publicHomeUrl($ownSite) : '/manage/'));
exit;
