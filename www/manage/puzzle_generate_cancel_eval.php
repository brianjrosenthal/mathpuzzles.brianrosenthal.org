<?php
// Gives up on a puzzle that is still being written (POST from the waiting
// page, or from the admin's list of requests), so another can be asked for.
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
$job = PuzzleGenerationManagement::findById($id);
$back = validate_relative_next_path($_POST['back'] ?? '');
if ($back === '') {
    $back = ManageUI::dashboardUrl($job ? (int)$job['user_id'] : (int)current_user()['id']) . '#write-me-a-puzzle';
}

try {
    PuzzleGenerationManagement::cancel(UserContext::getLoggedInUserContext(), $id);
    header('Location: ' . $back);
} catch (Throwable $e) {
    header('Location: ' . ManageUI::urlWith('/manage/', ['err' => 'Could not cancel: ' . $e->getMessage()]));
}
exit;
