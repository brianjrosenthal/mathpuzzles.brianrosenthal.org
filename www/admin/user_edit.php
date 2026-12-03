<?php
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/UserManagement.php';
require_once __DIR__ . '/../lib/SiteManagement.php';
Application::init();
require_admin();

// Get user ID
$userId = (int)($_GET['id'] ?? 0);
if ($userId <= 0) {
    header('Location: /admin/users.php');
    exit;
}

// Load user data
$user = UserManagement::findById($userId);
if (!$user) {
    header('Location: /admin/users.php?err=' . urlencode('User not found.'));
    exit;
}

$msg = $_GET['msg'] ?? null;
$err = $_GET['err'] ?? null;

// For repopulating form after errors - get from URL parameters or use current user data
$form = [];
foreach (['first_name', 'last_name', 'email', 'is_admin'] as $field) {
    $form[$field] = $_GET[$field] ?? ($user[$field] ?? '');
}
$form['grade'] = UserManagement::gradeOf($user);

$me = current_user();
$canEditAdmin = ((int)$user['id'] !== (int)$me['id']); // Can't change own admin status
$hasPassword = ($user['password_hash'] !== '');

$userName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
$site = SiteManagement::findByUserId($userId);
header_html('Edit ' . $userName);
?>

<div class="page-head">
  <h2>Edit <?= h($userName) ?></h2>
  <div class="actions">
    <?php if ($site): ?>
      <a class="button" href="/manage/?user_id=<?= (int)$userId ?>">Puzzles</a>
      <a class="button" href="/manage/site_settings.php?site_id=<?= (int)$site['id'] ?>">Site settings</a>
    <?php else: ?>
      <a class="button" href="/manage/?user_id=<?= (int)$userId ?>">Create site</a>
    <?php endif; ?>
    <a class="button" href="/admin/users.php">Back to Users</a>
  </div>
</div>
<?php if ($msg): ?><p class="flash"><?=h($msg)?></p><?php endif; ?>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>

<div class="card">
  <form method="post" action="/admin/user_edit_eval.php" class="stack">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="id" value="<?= (int)$userId ?>">

    <div class="grid form-grid">
      <label>First name
        <input type="text" name="first_name" value="<?=h($form['first_name'] ?? '')?>" required>
      </label>
      <label>Last name
        <input type="text" name="last_name" value="<?=h($form['last_name'] ?? '')?>" required>
      </label>
      <label>Email
        <input type="email" name="email" value="<?=h($form['email'] ?? '')?>" required<?= empty($user['email']) ? ' placeholder="needed before they can sign in"' : '' ?>>
      </label>
      <label>Grade <span class="hint">puzzles are written for this grade</span>
        <select name="grade">
          <?php foreach (UserManagement::GRADES as $g => $gradeName): ?>
            <option value="<?= $g ?>" <?= (int)($form['grade'] ?? UserManagement::DEFAULT_GRADE) === $g ? 'selected' : '' ?>><?=h($gradeName)?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>

    <?php if ($canEditAdmin): ?>
      <label class="inline">
        <input type="checkbox" name="is_admin" value="1" <?= !empty($form['is_admin']) ? 'checked' : '' ?>>
        Admin user
      </label>
    <?php else: ?>
      <p class="small">Admin status: <?= !empty($user['is_admin']) ? 'Yes' : 'No' ?> (cannot change your own admin status)</p>
    <?php endif; ?>

    <p class="small">
      <strong>Login:</strong>
      <?php if (!empty($user['email_verified_at'])): ?>
        <span class="status-verified">Active</span>
      <?php elseif (!$hasPassword): ?>
        <span class="status-pending">Awaiting account activation</span>
      <?php else: ?>
        <span class="status-pending">Pending email verification</span>
      <?php endif; ?>
      &nbsp;·&nbsp; <strong>Created:</strong> <?= h(date('M j, Y g:i A', strtotime($user['created_at']))) ?>
    </p>

    <div class="actions">
      <button class="button primary" type="submit">Update User</button>
    </div>
  </form>
</div>

<?php
// A link just made with "Get a Password Reset Link" (user_edit_eval.php): shown this once.
$resetLink = $_SESSION['reset_link'] ?? null;
unset($_SESSION['reset_link']);
if (is_array($resetLink) && (int)$resetLink['user_id'] === (int)$userId): ?>
  <div class="card" id="reset-link">
    <h3>Password link for <?=h($user['first_name'])?></h3>
    <p>Send them this link. Whoever opens it chooses a new password for this account, so send it only to them.</p>
    <div class="copy-row">
      <input type="text" id="reset-link-url" value="<?=h($resetLink['url'])?>" readonly onfocus="this.select()">
      <button type="button" class="button primary" data-copy-from="reset-link-url">Copy</button>
    </div>
    <p class="small">It works once and stops working after <?= UserManagement::RESET_LINK_HOURS ?> hours. Making another link for <?=h($user['first_name'])?> cancels this one. It will not be shown again after you leave this page.</p>
  </div>
<?php endif; ?>

<?php if ($canEditAdmin): ?>
  <div class="card">
    <h3>Account Actions</h3>
    <div class="actions">
      <form method="post" action="/admin/user_edit_eval.php">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="id" value="<?= (int)$userId ?>">
        <input type="hidden" name="action" value="send_verification">
        <button class="button" type="submit"><?= $hasPassword ? 'Re-send Email Verification' : 'Re-send Account Activation' ?></button>
      </form>
      <?php if ($hasPassword): ?>
        <form method="post" action="/admin/user_edit_eval.php">
          <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
          <input type="hidden" name="id" value="<?= (int)$userId ?>">
          <input type="hidden" name="action" value="send_reset">
          <button class="button" type="submit">Send Password Reset</button>
        </form>
      <?php endif; ?>
      <form method="post" action="/admin/user_edit_eval.php">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="id" value="<?= (int)$userId ?>">
        <input type="hidden" name="action" value="reset_link">
        <button class="button" type="submit"><?= $hasPassword ? 'Get a Password Reset Link' : 'Get a Set-Password Link' ?></button>
      </form>
      <form method="post" action="/admin/user_edit_eval.php">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="id" value="<?= (int)$userId ?>">
        <input type="hidden" name="action" value="delete">
        <button class="button danger" type="submit" data-confirm="Delete this user and their site? Only possible once their puzzles have been deleted. This cannot be undone.">Delete User</button>
      </form>
    </div>
  </div>
<?php endif; ?>

<?php footer_html(); ?>
