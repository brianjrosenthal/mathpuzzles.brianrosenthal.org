<?php
// "My look": pick the picture that stands for you and your site's colours.
// Someone who has no site yet gets one when they save. Evaluates to
// profile/look_eval.php. Someone signing in for the first time
// is sent here before anything else (login_eval.php), with ?welcome=1.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ManageUI.php';
Application::init();
require_login();

$me = current_user();
$site = SiteManagement::findByUserId((int)$me['id']);
$welcome = !empty($_GET['welcome']);

$err = $_SESSION['look_error'] ?? null;
$msg = $_SESSION['look_success'] ?? null;
unset($_SESSION['look_error'], $_SESSION['look_success']);

header_html('My look');
?>
<div class="page-head">
  <h2><?= $welcome ? 'Welcome, ' . h($me['first_name']) . '! Pick your look' : 'My look' ?></h2>
</div>
<?php if ($msg): ?><p class="flash"><?=h($msg)?></p><?php endif; ?>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>

<div class="card">
  <form method="post" action="/profile/look_eval.php" class="stack">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <?php if ($welcome): ?><input type="hidden" name="welcome" value="1"><?php endif; ?>

    <div class="stack" style="gap:8px">
      <label style="margin:0">Your picture <span class="hint">it shows next to your name and on your site</span></label>
      <?= ManageUI::avatarPickerHtml((string)($me['avatar'] ?? '')) ?>
    </div>

    <div class="stack" style="gap:8px">
      <label style="margin:0">Your site's colours<?php if (!$site): ?> <span class="hint">your own puzzle site is made for you when you save</span><?php endif; ?></label>
      <?= ManageUI::schemePickerHtml($site ? (string)$site['accent_color'] : SiteManagement::DEFAULT_ACCENT) ?>
    </div>

    <div class="actions">
      <button type="submit" class="button primary"><?= $welcome ? "That's me!" : 'Save my look' ?></button>
      <?php if (!$welcome): ?><a class="button" href="<?=h($site ? SiteResolver::publicHomeUrl($site) : '/manage/')?>">Cancel</a><?php endif; ?>
    </div>
  </form>
</div>
<?php footer_html(); ?>
