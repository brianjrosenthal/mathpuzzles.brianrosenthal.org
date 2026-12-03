<?php
// Admin: the most recent "Write me a puzzle" requests on every site, with how
// each went, the log of any that failed or is still running, and a way to
// cancel one that is stuck.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/PuzzleGenerationManagement.php';
Application::init();
require_admin();

$jobs = PuzzleGenerationManagement::listRecent(60);
$running = count(array_filter($jobs, static fn(array $j): bool => in_array($j['status'], ['running', 'importing'], true)));
$failed = count(array_filter($jobs, static fn(array $j): bool => $j['status'] === 'failed'));

header_html('Puzzle requests');
?>
<div class="page-head">
  <h2>Puzzle requests</h2>
  <a class="button" href="/admin/puzzle_requests.php">Refresh</a>
</div>
<p class="small">The last <?= count($jobs) ?> requests: <?= $running ?> being written now, <?= $failed ?> failed. A request whose process dies is started again once by itself; one with no result after <?= (int)(PuzzleGenerationManagement::STALE_AFTER_SECONDS / 60) ?> minutes is given up on. Logs are kept for requests that failed or are still running.</p>

<?php if (empty($jobs)): ?>
  <p class="small">No requests yet.</p>
<?php else: ?>
  <div class="card"><div class="table-scroll">
    <table class="list">
      <thead><tr><th>#</th><th>For</th><th>Asked for</th><th>Started</th><th>Took</th><th>Status</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($jobs as $j):
            $isRunning = in_array($j['status'], ['running', 'importing'], true);
            $log = $j['status'] === 'done' ? '' : PuzzleGenerationManagement::logTail((int)$j['id']); ?>
          <tr>
            <td><?= (int)$j['id'] ?></td>
            <td><?=h($j['first_name'])?></td>
            <td><?=h($j['requested_focus'])?></td>
            <td class="small"><?=h(date('M j, g:i:s a', strtotime((string)$j['created_at'])))?></td>
            <td><?= (int)$j['seconds'] ?>s</td>
            <td>
              <?php if ($j['status'] === 'done'): ?><span class="status-verified">Done</span>
              <?php elseif ($isRunning): ?><span class="status-pending">Writing…</span>
              <?php else: ?><span class="error-text">Failed</span><br><span class="small"><?=h($j['message'])?></span><?php endif; ?>
            </td>
            <td>
              <?php if ($isRunning): ?>
                <form method="post" action="/manage/puzzle_generate_cancel_eval.php">
                  <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
                  <input type="hidden" name="id" value="<?= (int)$j['id'] ?>">
                  <input type="hidden" name="back" value="/admin/puzzle_requests.php">
                  <button type="submit" class="button small danger" data-confirm="Cancel this request? <?=h($j['first_name'])?> can ask for another straight away.">Cancel</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
          <?php if ($log !== ''): ?>
            <tr><td></td><td colspan="6"><details><summary class="small">Log</summary><pre class="job-log"><?=h($log)?></pre></details></td></tr>
          <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div></div>
<?php endif; ?>
<?php footer_html(); ?>
