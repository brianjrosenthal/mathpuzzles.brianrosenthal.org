<?php
// Publishes or unpublishes a puzzle (POST from the editor or the owner bar).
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
$publish = !empty($_POST['publish']);
$next = validate_relative_next_path($_POST['next'] ?? '');

try {
    PuzzleManagement::setPublished(UserContext::getLoggedInUserContext(), $id, $publish);
    header('Location: ' . ($next !== '' ? $next : (PuzzleManagement::canRewrite(UserContext::getLoggedInUserContext()) ? '/manage/puzzle_edit.php?id=' . $id . '&' : '/manage/?') . 'msg=' . urlencode($publish ? 'Published! It is now on your site.' : 'Unpublished. Only you can see it now.')));
} catch (Throwable $e) {
    header('Location: /manage/puzzle_edit.php?id=' . $id . '&err=' . urlencode('Could not change publish state: ' . $e->getMessage()));
}
exit;
