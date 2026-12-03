<?php
// Puzzle editor, for admins only: a puzzle is written by Claude, and this is
// for repairing one. Its question, answer, level, URL name and publish state.
// The form evaluates to puzzle_edit_eval.php; publishing and deleting post to
// puzzle_publish_eval.php and puzzle_delete_eval.php.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ManageUI.php';
require_once __DIR__ . '/../lib/ContentAccess.php';
Application::init();
require_login();

$id = (int)($_GET['id'] ?? 0);
$puzzle = $id > 0 ? PuzzleManagement::findById($id) : null;
if (!$puzzle) {
    header('Location: /manage/?err=' . urlencode('Puzzle not found.'));
    exit;
}
$userId = (int)$puzzle['user_id'];
// Puzzles are written by Claude; only an admin can change one, to repair it.
if (!PuzzleManagement::canRewrite(UserContext::getLoggedInUserContext())) {
    header('Location: ' . ManageUI::urlWith(ManageUI::dashboardUrl((int)current_user()['id']), ['err' => 'Puzzles cannot be changed by hand. You can take one down or delete it from its page.']));
    exit;
}
$site = SiteManagement::findByUserId($userId);
$publicUrl = $site ? SiteResolver::puzzleUrl(SiteResolver::basePathFor($site), (string)$puzzle['slug']) : null;

$stash = ManageUI::takeForm('puzzle_edit_' . $id);
$form = $stash['data'] + $puzzle;
$err = $stash['err'] ?? ($_GET['err'] ?? null);
$msg = $_GET['msg'] ?? null;
$published = !empty($puzzle['is_published']);

header_html('Edit ' . $puzzle['title']);
?>
<div class="crumbs"><a href="<?=h(ManageUI::dashboardUrl($userId))?>">My Puzzles</a> › <?=h($puzzle['title'])?></div>
<div class="page-head">
  <h2><?=h($puzzle['title'])?> <?= $published ? '<span class="badge published">Published</span>' : '<span class="badge draft">Draft</span>' ?></h2>
  <div class="actions">
    <?php if ($publicUrl): ?><a class="button" href="<?=h($publicUrl)?>"><?= $published ? 'View page' : 'Preview' ?></a><?php endif; ?>
    <form method="post" action="/manage/puzzle_publish_eval.php">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="publish" value="<?= $published ? 0 : 1 ?>">
      <button type="submit" class="button <?= $published ? '' : 'primary' ?>"><?= $published ? 'Unpublish' : 'Publish' ?></button>
    </form>
  </div>
</div>
<?php if ($msg): ?><p class="flash"><?=h($msg)?></p><?php endif; ?>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>

<div class="card">
  <form method="post" action="/manage/puzzle_edit_eval.php" class="stack">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="id" value="<?= $id ?>">
    <?= ManageUI::nextInputHtml() ?>
    <?= ManageUI::puzzleFieldsHtml($form) ?>
    <label>URL name <span class="hint">the end of the puzzle's web address; changing it breaks links people already have</span>
      <input type="text" name="slug" value="<?=h($form['slug'])?>" required maxlength="80" pattern="[a-z0-9]+(-[a-z0-9]+)*">
    </label>
    <div class="actions">
      <button type="submit" class="button primary">Save</button>
      <a class="button" href="<?=h(ManageUI::nextOr(ManageUI::dashboardUrl($userId)))?>">Cancel</a>
    </div>
  </form>
</div>

<div class="card">
  <h3>Delete</h3>
  <form method="post" action="/manage/puzzle_delete_eval.php" class="actions">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="id" value="<?= $id ?>">
    <button type="submit" class="button danger" data-confirm="Delete the puzzle &quot;<?=h($puzzle['title'])?>&quot;? This cannot be undone.">Delete puzzle</button>
  </form>
</div>

<?= ApplicationUI::jsScript('/manage/manage.js') ?>
<?php footer_html(); ?>
