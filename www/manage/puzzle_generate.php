<?php
// Waiting page for a puzzle being written by Claude. Polls
// puzzle_generate_status_eval.php and moves on to the puzzle's page on the
// site once it has been published. Started by puzzle_generate_eval.php.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ManageUI.php';
Application::init();
require_login();

$ctx = UserContext::getLoggedInUserContext();
$job = PuzzleGenerationManagement::findById((int)($_GET['id'] ?? 0));
if (!$job || !ContentAccess::canEdit($ctx, (int)$job['user_id'])) {
    header('Location: /manage/?err=' . urlencode('That puzzle request could not be found.'));
    exit;
}
$userId = (int)$job['user_id'];

// Reloading the page (or arriving with JavaScript off) also moves things along.
$job = PuzzleGenerationManagement::refresh($ctx, (int)$job['id']);
$state = PuzzleGenerationManagement::statusFor($job);
if ($state['redirect'] !== null) {
    header('Location: ' . $state['redirect']);
    exit;
}
$failed = $state['status'] === PuzzleGenerationManagement::STATUS_FAILED;

header_html('Writing a puzzle');
?>
<div class="crumbs"><a href="<?=h(ManageUI::dashboardUrl($userId))?>">My Puzzles</a> › Writing a puzzle</div>

<div class="card generate-wait" id="generate-wait" data-job="<?= (int)$job['id'] ?>" data-csrf="<?=h(csrf_token())?>" data-done="<?= $failed ? 1 : 0 ?>">
  <h2 id="generate-title"><?= $failed ? 'That did not work' : 'Writing your puzzle…' ?></h2>
  <?php if (trim((string)$job['requested_focus']) !== ''): ?>
    <p class="small">You asked for: <?=h($job['requested_focus'])?></p>
  <?php endif; ?>
  <p id="generate-text" class="<?= $failed ? 'error' : '' ?>"><?= $failed
      ? h($state['message'])
      : 'This usually takes a minute or so, longer for a hard one: the puzzle is written, then solved again from scratch to check the answer. When it is ready it is published on your site and you are taken to it. You can leave this page; the puzzle will appear on your site either way.' ?></p>
  <p class="generate-spinner" id="generate-spinner" aria-hidden="true" <?= $failed ? 'hidden' : '' ?>>&#10022;</p>
  <div class="actions" id="generate-actions" <?= $failed ? '' : 'hidden' ?>>
    <a class="button primary" href="<?=h(ManageUI::dashboardUrl($userId))?>">Back to my puzzles</a>
    <a class="button" href="<?=h(ManageUI::dashboardUrl($userId))?>#write-me-a-puzzle">Try again</a>
  </div>
  <?php if (!$failed): ?>
    <form method="post" action="/manage/puzzle_generate_cancel_eval.php" id="generate-cancel" class="generate-cancel">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="id" value="<?= (int)$job['id'] ?>">
      <button type="submit" class="button small">Stop and ask again</button>
    </form>
  <?php endif; ?>
  <noscript><p class="small"><a href="">Check again</a></p></noscript>
</div>
<?= ApplicationUI::jsScript('/manage/manage.js') ?>
<?php footer_html(); ?>
