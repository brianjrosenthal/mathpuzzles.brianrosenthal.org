<?php
// AJAX (POST): polled by manage/puzzle_generate.php while a puzzle is being
// written. Brings the job up to date (which saves the finished puzzle as a
// draft) and returns JSON: {status, message, redirect}.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/Application.php';
require_once __DIR__ . '/../lib/PuzzleGenerationManagement.php';
Application::init();

header('Content-Type: application/json; charset=UTF-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !current_user()) {
    http_response_code(403);
    echo json_encode(['status' => 'failed', 'message' => 'Please sign in again.']);
    exit;
}
require_csrf();

try {
    $job = PuzzleGenerationManagement::refresh(UserContext::getLoggedInUserContext(), (int)($_POST['id'] ?? 0));
    echo json_encode(PuzzleGenerationManagement::statusFor($job));
} catch (Throwable $e) {
    http_response_code(404);
    echo json_encode(['status' => 'failed', 'message' => 'That puzzle request could not be found.']);
}
