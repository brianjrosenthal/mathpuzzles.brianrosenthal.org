<?php
// Authoring dashboard: one user's puzzles, with links to the public pages and
// the editor. Admins can switch between users.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ManageUI.php';
Application::init();
require_login();

$target = ManageUI::targetUser($_GET['user_id'] ?? null);
$userId = (int)$target['id'];
$site = SiteManagement::findByUserId($userId);
$me = current_user();
$isMe = ((int)$me['id'] === $userId);

$msg = $_GET['msg'] ?? null;
$err = $_GET['err'] ?? null;

header_html($isMe ? 'My Puzzles' : $target['first_name'] . "'s puzzles");
?>

<?= ManageUI::siteSwitcherHtml($userId) ?>

<?php if ($msg): ?><p class="flash"><?=h($msg)?></p><?php endif; ?>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>

<?php if (!$site): ?>
  <div class="card">
    <h2><?= $isMe ? 'Welcome!' : h($target['first_name']) . ' has no site yet' ?></h2>
    <p><?= $isMe ? 'You don\'t have a puzzle site yet. Create one to start writing puzzles.' : 'Create their site so they can start writing puzzles.' ?></p>
    <form method="post" action="/manage/site_create_eval.php" class="stack">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="user_id" value="<?= $userId ?>">
      <label>Site title
        <input type="text" name="title" value="<?=h(SiteManagement::defaultTitleFor((string)$target['first_name']))?>" required maxlength="150">
      </label>
      <div class="actions"><button type="submit" class="button primary">Create site</button></div>
    </form>
  </div>
<?php else: ?>
  <div class="page-head">
    <h2><?=h($site['title'])?></h2>
    <div class="actions">
      <a class="button primary" href="/manage/puzzle_add.php?user_id=<?= $userId ?>">+ New puzzle</a>
      <a class="button" href="<?=h(SiteResolver::publicHomeUrl($site))?>">View site</a>
      <a class="button" href="/manage/site_settings.php?site_id=<?= (int)$site['id'] ?>">Site settings</a>
    </div>
  </div>
  <p class="small">
    <?php $canonical = SiteResolver::canonicalHomeUrl($site); ?>
    Live at <a href="<?=h($canonical)?>"><?=h($canonical)?></a>
    <?php if (empty($site['is_public'])): ?> · <span class="status-pending">Not public</span><?php endif; ?>
  </p>

  <div class="card">
    <h3>Puzzles</h3>
    <?= ManageUI::puzzleListHtml(PuzzleManagement::listForUser($userId, true), $site, $userId) ?>
  </div>

  <?= ManageUI::generateFormHtml($userId) ?>
<?php endif; ?>

<?php footer_html(); ?>
