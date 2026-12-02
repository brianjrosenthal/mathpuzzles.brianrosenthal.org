<?php
// Login form: pick your picture and name, type your password. Evaluates to login_eval.php
// (see docs/php-guidelines.md: one purpose per file). A child's site can only
// be seen signed in (SitePages), so visitors to it land here; the card is then
// branded with that site's title and its owner's name is already picked.
// After signing in everyone lands on their own site (login_eval.php).
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/Application.php';
require_once __DIR__ . '/lib/ApplicationUI.php';
require_once __DIR__ . '/lib/SiteResolver.php';
require_once __DIR__ . '/lib/UserManagement.php';
require_once __DIR__ . '/lib/Avatars.php';
require_once __DIR__ . '/settings.php';

Application::init();

function h($s) {
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

$next = validate_relative_next_path($_GET['next'] ?? '');

// If already logged in, honor safe next target if present
if (current_user()) {
    header('Location: ' . ($next ?: after_sign_in_url(current_user())));
    exit;
}

// Which site the visitor was heading for, if any: the one this hostname
// belongs to (a subdomain or custom domain), else the one named by the first
// segment of ?next= on the main host ("/eve/puzzles/").
$resolved = SiteResolver::resolveFromRequest();
$site = $resolved['is_custom_domain'] ? $resolved['site'] : null;
if ($site === null && $next !== '') {
    $site = SiteResolver::resolve(request_host(), (string)parse_url($next, PHP_URL_PATH),
        [SiteManagement::class, 'findBySlug'], [SiteManagement::class, 'findByDomain'])['site'];
}
$brandTitle = $site !== null ? (string)$site['title'] : Settings::siteTitle();

// One-shot flash values set by login_eval.php on failure
$error = $_SESSION['login_error'] ?? null;
$pickedUserId = (int)($_SESSION['login_user_id'] ?? 0);
unset($_SESSION['login_error'], $_SESSION['login_user_id']);
if ($pickedUserId === 0 && $site !== null) {
    $pickedUserId = (int)$site['user_id'];
}
$people = UserManagement::listForLogin();

$verified = !empty($_GET['verified']);
$verifyError = !empty($_GET['verify_error']);
$resetDone = !empty($_GET['reset']);
?>
<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Login - <?=h($brandTitle)?></title>
<?=ApplicationUI::cssLink('/styles.css')?></head>
<body class="auth">
  <div class="card auth-card wide">
    <div class="auth-mark" aria-hidden="true">&#10022;</div>
    <h1><?=h($brandTitle)?></h1>
    <p class="subtitle"><?= $site !== null ? 'Sign in to see the puzzles' : 'Sign in to see and write puzzles' ?></p>
    <?php if (!empty($verified)): ?><p class="flash">Email verified. You can now sign in.</p><?php endif; ?>
    <?php if (!empty($resetDone)): ?><p class="flash">Your password has been reset. You can now sign in.</p><?php endif; ?>
    <?php if (!empty($verifyError)): ?><p class="error">Invalid or expired verification link.</p><?php endif; ?>

    <?php if($error): ?><p class="error"><?=h($error)?></p><?php endif; ?>

    <form method="post" action="/login_eval.php" class="stack">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <?php if (!empty($next)): ?>
        <input type="hidden" name="next" value="<?= h($next) ?>">
      <?php endif; ?>
      <fieldset class="person-picker">
        <legend>Who are you?</legend>
        <?php foreach ($people as $person): ?>
          <label class="person-option">
            <input type="radio" name="user_id" value="<?= $person['id'] ?>" <?= $person['id'] === $pickedUserId ? 'checked' : '' ?> required>
            <?= Avatars::svg($person['avatar'], 56, $person['label']) ?>
            <span><?=h($person['label'])?></span>
          </label>
        <?php endforeach; ?>
      </fieldset>
      <label>Password
        <input type="password" name="password" autocomplete="current-password" required <?= $pickedUserId > 0 ? 'autofocus' : '' ?>>
      </label>
      <label class="inline"><input type="checkbox" name="public_computer" value="1"> This is a public computer</label>
      <div class="actions">
        <button type="submit" class="button primary">Sign in</button>
      </div>
    </form>
    <p class="small" style="margin-bottom:0;margin-top:0.75rem;"><a href="/forgot_password.php">Forgot your password?</a></p>
  </div>
</body></html>
