<?php
// Checks a reader's answer to a puzzle (POST from the "Your answer" box on a
// puzzle page; see SiteUI::answerBoxHtml). main.js posts it in the background
// and gets JSON back:
//   {ok, correct, first_time, message, solvers, trophies: [{title, how, icon_svg}], next_html, solution_html, explanations_html}
// Without JavaScript the form posts normally and the reader is sent back to
// the puzzle with ?answer=right|wrong. The puzzle's answer itself is never sent.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/Application.php';
require_once __DIR__ . '/lib/PuzzleAnswerManagement.php';
require_once __DIR__ . '/lib/SiteUI.php';
require_once __DIR__ . '/lib/LeaderboardManagement.php';
Application::init();

$wantsJson = strpos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
$back = validate_relative_next_path($_POST['back'] ?? '');
$back = $back !== '' ? strtok($back, '?#') : '/';

/** Reply in whichever form the request asked for, and stop. */
function answer_reply(bool $wantsJson, string $back, array $json, string $verdict): void {
    if ($wantsJson) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($json);
    } else {
        header('Location: ' . $back . '?answer=' . $verdict . '#answer');
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /');
    exit;
}
if (!current_user()) {
    http_response_code(403);
    answer_reply($wantsJson, '/login.php', ['ok' => false, 'message' => 'Please sign in again.'], 'wrong');
}
require_csrf();

$ctx = UserContext::getLoggedInUserContext();
$puzzleId = (int)($_POST['id'] ?? 0);

try {
    $result = PuzzleAnswerManagement::submit($ctx, $puzzleId, (string)($_POST['answer'] ?? ''), (string)($_POST['explanation'] ?? ''));
} catch (InvalidArgumentException $e) {
    answer_reply($wantsJson, $back, ['ok' => false, 'message' => $e->getMessage()], 'wrong');
} catch (Throwable $e) {
    http_response_code(500);
    answer_reply($wantsJson, $back, ['ok' => false, 'message' => 'Something went wrong. Please try again.'], 'wrong');
}

if (!$result['correct']) {
    answer_reply($wantsJson, $back, [
        'ok' => true, 'correct' => false,
        'message' => 'Not quite. Have another think and try again.',
    ], 'wrong');
}

// Leaderboard points: for the first time this reader solves this puzzle.
$solvedPuzzle = (array)PuzzleManagement::findById($puzzleId);
$earned = $result['first_time'] ? ' +' . LeaderboardManagement::pointsFor($solvedPuzzle) . ' points' : '';

// Trophies for a reader without JavaScript are celebrated on the page they land on.
if (!$wantsJson && $result['trophies'] !== []) {
    $_SESSION['new_trophies'] = array_merge($_SESSION['new_trophies'] ?? [], $result['trophies']);
}
answer_reply($wantsJson, $back, [
    'ok' => true, 'correct' => true, 'first_time' => $result['first_time'],
    'message' => $result['first_time'] ? 'You got it!' . $earned : 'Right again!',
    'solvers' => SiteUI::solversLabel(PuzzleAnswerManagement::solverCount($puzzleId)),
    'trophies' => array_map(static fn(array $t): array => [
        'title' => $t['title'], 'how' => $t['how'], 'icon_svg' => SiteUI::trophyIconSvg((string)$t['icon']),
    ], $result['trophies']),
    // What to do next: ask for another puzzle, right there in the answer box.
    'next_html' => SiteUI::writeMeAPuzzleInlineHtml(),
    // Now that they have solved it they may read the solution and how others did.
    'solution_html' => SiteUI::solutionHtml($solvedPuzzle),
    'explanations_html' => SiteUI::explanationsHtml(PuzzleAnswerManagement::explanationsFor($puzzleId)),
], 'right');
