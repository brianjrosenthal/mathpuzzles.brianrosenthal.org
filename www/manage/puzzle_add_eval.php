<?php
// Evaluates the "new puzzle" form (POST from manage/puzzle_add.php).
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ManageUI.php';
Application::init();
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /manage/');
    exit;
}
require_csrf();

$target = ManageUI::targetUser($_POST['user_id'] ?? null);
$userId = (int)$target['id'];
$publish = !empty($_POST['publish']);
$data = ManageUI::puzzleDataFromPost();
$next = validate_relative_next_path($_POST['next'] ?? '');

try {
    $id = PuzzleManagement::create(UserContext::getLoggedInUserContext(), $userId, $data + ['is_published' => $publish]);
    if ($publish) {
        $puzzle = PuzzleManagement::findById($id);
        $site = SiteManagement::findByUserId($userId);
        header('Location: ' . SiteResolver::puzzleUrl(SiteResolver::basePathFor($site), (string)$puzzle['slug']));
    } else {
        header('Location: /manage/puzzle_edit.php?id=' . $id . '&msg=' . urlencode('Draft saved. Publish it when it is ready.'));
    }
    exit;
} catch (Throwable $e) {
    ManageUI::stashForm('puzzle_add_' . $userId, $data, $e->getMessage());
    header('Location: ' . ManageUI::urlWith('/manage/puzzle_add.php', ['user_id' => $userId] + ($next !== '' ? ['next' => $next] : [])));
    exit;
}
