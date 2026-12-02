<?php
// Deletes a puzzle (POST from the editor or the owner bar).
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
$puzzle = PuzzleManagement::findById($id);
$dash = ManageUI::dashboardUrl($puzzle ? (int)$puzzle['user_id'] : (int)current_user()['id']);
$next = validate_relative_next_path($_POST['next'] ?? '');

try {
    PuzzleManagement::delete(UserContext::getLoggedInUserContext(), $id);
    header('Location: ' . ($next !== '' ? $next : ManageUI::urlWith($dash, ['msg' => 'Puzzle deleted.'])));
} catch (Throwable $e) {
    header('Location: ' . ManageUI::urlWith($dash, ['err' => 'Could not delete the puzzle: ' . $e->getMessage()]));
}
exit;
