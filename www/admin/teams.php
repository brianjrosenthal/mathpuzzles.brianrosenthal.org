<?php
// Admin: make teams and put people in them. The team leaderboard adds up each
// team's points. Evaluates to admin/teams_eval.php.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/TeamManagement.php';
require_once __DIR__ . '/../lib/LeaderboardManagement.php';
require_once __DIR__ . '/../lib/UserManagement.php';
require_once __DIR__ . '/../lib/Avatars.php';
Application::init();
require_admin();

$msg = $_GET['msg'] ?? null;
$err = $_GET['err'] ?? null;

header_html('Teams');

if (!TeamManagement::isAvailable()): ?>
  <div class="page-head"><h2>Teams</h2></div>
  <p class="error">Teams need a database update that has not been applied yet. Apply <code>004_teams.sql</code> under <a href="/admin/migrations.php">Admin → Migrations</a>, then come back.</p>
<?php footer_html(); return; endif;

$teams = TeamManagement::listTeams();
$teamByUser = TeamManagement::teamIdsByUser();
$users = UserManagement::listUsers();
usort($users, static fn(array $a, array $b): int => strcasecmp($a['first_name'] . ' ' . $a['last_name'], $b['first_name'] . ' ' . $b['last_name']));
?>
<div class="page-head">
  <h2>Teams</h2>
  <a class="button" href="/leaderboard/teams/">See the team leaderboard</a>
</div>
<?php if ($msg): ?><p class="flash"><?=h($msg)?></p><?php endif; ?>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>
<p class="small">A team's score is the sum of its members' points on the leaderboard. A person can be in one team at a time.</p>

<div class="card">
  <h3>Teams</h3>
  <?php if (empty($teams)): ?>
    <p class="small">No teams yet. Make the first one below.</p>
  <?php else: ?>
    <div class="table-scroll"><table class="list">
      <thead><tr><th>Name</th><th>People</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($teams as $t): ?>
          <tr>
            <td>
              <form method="post" action="/admin/teams_eval.php" class="inline-form">
                <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
                <input type="hidden" name="action" value="rename">
                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                <input type="text" name="name" value="<?=h($t['name'])?>" maxlength="<?= TeamManagement::MAX_NAME_CHARS ?>" required aria-label="Team name">
                <button type="submit" class="button small">Rename</button>
              </form>
            </td>
            <td><?= (int)$t['member_count'] ?></td>
            <td>
              <form method="post" action="/admin/teams_eval.php">
                <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                <button type="submit" class="button small danger" data-confirm="Delete the team &quot;<?=h($t['name'])?>&quot;? Its people keep their accounts and points; they will just be in no team.">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>

  <form method="post" action="/admin/teams_eval.php" class="inline-form" style="margin-top:14px">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="action" value="create">
    <input type="text" name="name" maxlength="<?= TeamManagement::MAX_NAME_CHARS ?>" required placeholder="New team name" aria-label="New team name">
    <button type="submit" class="button primary">Add team</button>
  </form>
</div>

<div class="card">
  <h3>Who is on which team</h3>
  <?php if (empty($teams)): ?>
    <p class="small">Add a team first.</p>
  <?php else: ?>
    <form method="post" action="/admin/teams_eval.php" class="stack">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="assign">
      <div class="table-scroll"><table class="list">
        <thead><tr><th>Person</th><th>Team</th></tr></thead>
        <tbody>
          <?php foreach ($users as $u): $current = $teamByUser[(int)$u['id']] ?? 0; ?>
            <tr>
              <td><?= Avatars::svg((string)($u['avatar'] ?? ''), 28, (string)$u['first_name']) ?>
                  <?=h(trim($u['first_name'] . ' ' . $u['last_name']))?></td>
              <td>
                <select name="team[<?= (int)$u['id'] ?>]" aria-label="Team for <?=h($u['first_name'])?>">
                  <option value="0">No team</option>
                  <?php foreach ($teams as $t): ?>
                    <option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === $current ? 'selected' : '' ?>><?=h($t['name'])?></option>
                  <?php endforeach; ?>
                </select>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
      <div class="actions"><button type="submit" class="button primary">Save teams</button></div>
    </form>
  <?php endif; ?>
</div>
<div class="card">
  <h3>Start a new round</h3>
  <p>Put everyone, and so every team, back to 0 points.</p>
  <ul class="small">
    <li>Nothing is deleted. Puzzles, answers, the ticks on solved puzzles, explanations and trophies all stay.</li>
    <li>From then on, points come only from puzzles someone solves for the first time. A puzzle they had already solved earns nothing again.</li>
    <li>It cannot be undone from here.</li>
  </ul>
  <?php $resetAt = LeaderboardManagement::pointsResetAt(); ?>
  <p class="small"><?= $resetAt !== '' ? 'Points were last zeroed on ' . h(date('F j, Y \\a\\t g:i a', strtotime($resetAt))) . ' (server time).' : 'Points have never been zeroed.' ?></p>
  <form method="post" action="/admin/points_reset_eval.php">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <button type="submit" class="button danger" data-confirm="Put everyone back to 0 points and start a new round? This cannot be undone.">Zero out the points</button>
  </form>
</div>
<?php footer_html(); ?>
