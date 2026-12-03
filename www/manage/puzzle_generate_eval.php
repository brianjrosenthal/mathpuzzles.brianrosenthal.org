<?php
// Starts writing a puzzle with Claude (POST from the "Write me a puzzle"
// form), then sends the browser to the waiting page.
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

try {
    $likeId = (int)($_POST['like'] ?? 0);
    if ($likeId > 0) {
        // "Generate another puzzle like this one", from a puzzle's page.
        $id = PuzzleGenerationManagement::startLike(UserContext::getLoggedInUserContext(), $userId, $likeId);
    } else {
        $id = PuzzleGenerationManagement::start(
            UserContext::getLoggedInUserContext(), $userId,
            '',      // no free-text wishes: a puzzle is a level and a topic
            (string)($_POST['level'] ?? PuzzleGenerationManagement::DEFAULT_LEVEL),
            (string)($_POST['topic'] ?? '')
        );
    }
    header('Location: /manage/puzzle_generate.php?id=' . $id);
} catch (Throwable $e) {
    // A job already under way is not an error worth a red box: go and wait for it.
    $running = PuzzleGenerationManagement::findRunningForUser($userId);
    if ($running !== null) {
        header('Location: /manage/puzzle_generate.php?id=' . (int)$running['id']);
    } else {
        header('Location: ' . ManageUI::urlWith(ManageUI::dashboardUrl($userId), ['err' => $e->getMessage()]));
    }
}
exit;
