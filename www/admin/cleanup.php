<?php
// Admin: delete the puzzles that are not as Claude wrote them (written by hand,
// or edited by hand afterwards), after showing exactly which ones. Evaluates
// to admin/cleanup_eval.php.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/PuzzleManagement.php';
require_once __DIR__ . '/../lib/SiteManagement.php';
require_once __DIR__ . '/../lib/SiteResolver.php';
Application::init();
require_admin();

$msg = $_GET['msg'] ?? null;
$err = $_GET['err'] ?? null;
$doomed = PuzzleManagement::listNotAsWritten();
$total = (int)pdo()->query('SELECT COUNT(*) FROM puzzles')->fetchColumn();

header_html('Clean up puzzles');
?>
<div class="page-head"><h2>Clean up puzzles</h2></div>
<?php if ($msg): ?><p class="flash"><?=h($msg)?></p><?php endif; ?>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>

<div class="card">
  <h3>Delete hand-made and hand-edited puzzles</h3>
  <p>Puzzles are now written only by "Write me a puzzle". This deletes the ones that are not as Claude wrote them:</p>
  <ul class="small">
    <li><b>Written by hand</b>: made with the old "New puzzle" form, or loaded from a file, so not by "Write me a puzzle".</li>
    <li><b>Edited by hand</b>: written by Claude, then changed in the editor. The record does not say which part was changed, so any edit counts, whether to the hint, the answer, the level or the wording.</li>
  </ul>
  <p class="small">Accounts, sites, teams and every other puzzle stay. The answers given to a deleted puzzle go with it, so its points go too. Trophies are then worked out again: one that depended on deleted puzzles is taken away. This cannot be undone.</p>

  <?php if (empty($doomed)): ?>
    <p class="flash">Nothing to clean up: all <?= $total ?> puzzles are as Claude wrote them.</p>
  <?php else: ?>
    <p><b><?= count($doomed) ?></b> of <?= $total ?> puzzles would be deleted:</p>
    <div class="table-scroll"><table class="list">
      <thead><tr><th>Whose</th><th>Puzzle</th><th>Why</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($doomed as $p): $site = SiteManagement::findByUserId($p['user_id']); ?>
          <tr>
            <td><?=h($p['first_name'])?></td>
            <td><?php if ($site): ?><a href="<?=h(SiteResolver::puzzleUrl(SiteResolver::basePathFor($site), $p['slug']))?>"><?=h($p['title'])?></a><?php else: ?><?=h($p['title'])?><?php endif; ?></td>
            <td><?=h(ucfirst($p['why']))?></td>
            <td><?= $p['is_published'] ? '' : '<span class="badge draft">Draft</span>' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
    <form method="post" action="/admin/cleanup_eval.php" style="margin-top:14px">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="expected" value="<?= count($doomed) ?>">
      <button type="submit" class="button danger" data-confirm="Delete these <?= count($doomed) ?> puzzles? This cannot be undone.">Delete these <?= count($doomed) ?> puzzles</button>
    </form>
  <?php endif; ?>
</div>
<?php footer_html(); ?>
