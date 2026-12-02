<?php
// "New puzzle" form. Evaluates to puzzle_add_eval.php, which saves a draft or
// publishes straight away depending on the button pressed.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ManageUI.php';
Application::init();
require_login();

$target = ManageUI::targetUser($_GET['user_id'] ?? null);
$userId = (int)$target['id'];
if (!SiteManagement::findByUserId($userId)) {
    header('Location: ' . ManageUI::dashboardUrl($userId));
    exit;
}

$stash = ManageUI::takeForm('puzzle_add_' . $userId);
$form = $stash['data'];
$err = $stash['err'];

header_html('New puzzle');
?>
<div class="crumbs"><a href="<?=h(ManageUI::dashboardUrl($userId))?>">My Puzzles</a> › New puzzle</div>
<div class="page-head">
  <h2>New puzzle</h2>
</div>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>

<div class="card">
  <form method="post" action="/manage/puzzle_add_eval.php" class="stack">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="user_id" value="<?= $userId ?>">
    <?= ManageUI::nextInputHtml() ?>
    <?= ManageUI::puzzleFieldsHtml($form) ?>
    <div class="actions">
      <button type="submit" name="publish" value="1" class="button primary">Publish</button>
      <button type="submit" name="publish" value="0" class="button">Save as a draft</button>
      <a class="button" href="<?=h(ManageUI::nextOr(ManageUI::dashboardUrl($userId)))?>">Cancel</a>
    </div>
    <p class="small">A draft is only visible to you. You can check your puzzle with a preview before you publish it.</p>
  </form>
</div>
<?= ManageUI::generateFormHtml($userId) ?>
<?= ApplicationUI::jsScript('/manage/manage.js') ?>
<?php footer_html(); ?>
