<?php
// Evaluates the puzzle editor's form (POST from manage/puzzle_edit.php).
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ManageUI.php';
Application::init();
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /manage/');
    exit;
}
require_csrf();

$id = (int)($_POST['id'] ?? 0);
$data = ManageUI::puzzleDataFromPost() + ['slug' => (string)($_POST['slug'] ?? '')];
$next = validate_relative_next_path($_POST['next'] ?? '');

try {
    PuzzleManagement::update(UserContext::getLoggedInUserContext(), $id, $data);
    if ($next !== '') {
        // "next" is the public puzzle page the owner came from; its address
        // follows the URL name, which this save may have changed.
        $puzzle = PuzzleManagement::findById($id);
        $site = SiteManagement::findByUserId((int)$puzzle['user_id']);
        header('Location: ' . ($site ? SiteResolver::puzzleUrl(SiteResolver::basePathFor($site), (string)$puzzle['slug']) : $next));
    } else {
        header('Location: /manage/puzzle_edit.php?id=' . $id . '&msg=' . urlencode('Puzzle saved.'));
    }
    exit;
} catch (Throwable $e) {
    ManageUI::stashForm('puzzle_edit_' . $id, $data, $e->getMessage());
    header('Location: /manage/puzzle_edit.php?id=' . $id . ($next !== '' ? '&next=' . urlencode($next) : ''));
    exit;
}
