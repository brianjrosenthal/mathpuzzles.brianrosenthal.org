<?php
// Deletes the hand-made and hand-edited puzzles listed on admin/cleanup.php,
// then works everyone's trophies out again.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/PuzzleManagement.php';
require_once __DIR__ . '/../lib/TrophyManagement.php';
Application::init();
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /admin/cleanup.php');
    exit;
}
require_csrf();

$ctx = UserContext::getLoggedInUserContext();
try {
    // The button named a number; if the list has changed since the page was
    // shown, show the new list instead of deleting something unseen.
    if ((int)($_POST['expected'] ?? -1) !== count(PuzzleManagement::listNotAsWritten())) {
        throw new RuntimeException('The list changed while you were looking at it. Check it again.');
    }
    $deleted = PuzzleManagement::deleteNotAsWritten($ctx);
    $trophies = TrophyManagement::recalculateAll($ctx);
    $msg = 'Deleted ' . $deleted . ($deleted === 1 ? ' puzzle' : ' puzzles') . '.'
         . ($trophies > 0 ? ' Took away ' . $trophies . ($trophies === 1 ? ' trophy that depended on them.' : ' trophies that depended on them.') : ' No trophies were affected.');
    header('Location: /admin/cleanup.php?msg=' . urlencode($msg));
} catch (Throwable $e) {
    header('Location: /admin/cleanup.php?err=' . urlencode($e->getMessage()));
}
exit;
