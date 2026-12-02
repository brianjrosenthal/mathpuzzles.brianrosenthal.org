<?php
// Zeroes everyone's leaderboard points to start a new round (POST from the
// button on admin/teams.php). Nothing is deleted: see LeaderboardManagement.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/LeaderboardManagement.php';
Application::init();
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /admin/teams.php');
    exit;
}
require_csrf();

try {
    LeaderboardManagement::resetPoints(UserContext::getLoggedInUserContext());
    header('Location: /admin/teams.php?msg=' . urlencode('Everyone is back to 0 points. A new round starts now.'));
} catch (Throwable $e) {
    header('Location: /admin/teams.php?err=' . urlencode('Could not zero the points: ' . $e->getMessage()));
}
exit;
