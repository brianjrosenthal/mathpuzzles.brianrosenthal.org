<?php
// Evaluates the forms on admin/teams.php: add, rename or delete a team, and
// save who is on which team.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/TeamManagement.php';
Application::init();
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /admin/teams.php');
    exit;
}
require_csrf();

$ctx = UserContext::getLoggedInUserContext();
$action = (string)($_POST['action'] ?? '');
$id = (int)($_POST['id'] ?? 0);

try {
    switch ($action) {
        case 'create':
            TeamManagement::create($ctx, (string)($_POST['name'] ?? ''));
            $msg = 'Team added. Now put people in it below.';
            break;
        case 'rename':
            TeamManagement::rename($ctx, $id, (string)($_POST['name'] ?? ''));
            $msg = 'Team renamed.';
            break;
        case 'delete':
            TeamManagement::delete($ctx, $id);
            $msg = 'Team deleted.';
            break;
        case 'assign':
            $changed = TeamManagement::assignMany($ctx, is_array($_POST['team'] ?? null) ? $_POST['team'] : []);
            $msg = $changed === 0 ? 'Nothing changed.' : ($changed === 1 ? '1 person moved.' : $changed . ' people moved.');
            break;
        default:
            throw new InvalidArgumentException('Unknown action.');
    }
    header('Location: /admin/teams.php?msg=' . urlencode($msg));
} catch (Throwable $e) {
    header('Location: /admin/teams.php?err=' . urlencode($e->getMessage()));
}
exit;
