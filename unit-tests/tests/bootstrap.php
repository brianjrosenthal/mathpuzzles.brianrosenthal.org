<?php
declare(strict_types=1);

// Test bootstrap: load the app, then point every pdo() call at a dedicated
// test database (recreated from schema.sql on every run) so tests never touch
// the real database.

require_once __DIR__ . '/../../www/config.php';
require_once __DIR__ . '/../../www/lib/UserManagement.php';
require_once __DIR__ . '/../../www/lib/ActivityLog.php';
require_once __DIR__ . '/../../www/lib/Slugger.php';
require_once __DIR__ . '/../../www/lib/MarkdownRenderer.php';
require_once __DIR__ . '/../../www/lib/SiteManagement.php';
require_once __DIR__ . '/../../www/lib/SiteResolver.php';
require_once __DIR__ . '/../../www/lib/PuzzleManagement.php';
require_once __DIR__ . '/../../www/lib/AnswerChecker.php';
require_once __DIR__ . '/../../www/lib/Avatars.php';
require_once __DIR__ . '/../../www/lib/TrophyManagement.php';
require_once __DIR__ . '/../../www/lib/PuzzleAnswerManagement.php';
require_once __DIR__ . '/../../www/lib/SiteUI.php';
require_once __DIR__ . '/../../www/lib/LeaderboardManagement.php';
require_once __DIR__ . '/../../www/lib/TeamManagement.php';
require_once __DIR__ . '/../../www/lib/PuzzleGenerationManagement.php';
require_once __DIR__ . '/../../www/lib/MigrationRunner.php';

// Always the configured database's name plus _test, so the real one is never touched.
define('TEST_DB_NAME', DB_NAME . '_test');

$server = new PDO(
    'mysql:host=' . DB_HOST . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec('DROP DATABASE IF EXISTS `' . TEST_DB_NAME . '`');
$server->exec('CREATE DATABASE `' . TEST_DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

$testPdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . TEST_DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
$testPdo->exec((string)file_get_contents(__DIR__ . '/../../www/schema.sql'));

set_pdo_for_testing($testPdo);

// Helper for tests: wipe all domain tables back to a clean slate.
function test_reset_all(): void {
    $pdo = pdo();
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ([
        'activity_log', 'emails_sent',
        'team_members', 'teams', 'user_trophies', 'puzzle_answers', 'puzzle_generations', 'puzzles', 'sites',
        'users',
    ] as $table) {
        $pdo->exec('TRUNCATE TABLE ' . $table);
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    // Settings a test may have written; the seeded ones (site title, timezone) stay.
    $pdo->exec("DELETE FROM settings WHERE key_name = 'points_reset_at'");
}

// Helper for tests: seed a verified admin and return their UserContext.
function test_seed_admin(string $email = 'admin@example.com'): UserContext {
    $st = pdo()->prepare(
        "INSERT INTO users (first_name, last_name, email, password_hash, is_admin, email_verified_at)
         VALUES ('Admin', 'User', ?, 'hash', 1, NOW())"
    );
    $st->execute([$email]);
    $ctx = new UserContext((int)pdo()->lastInsertId(), true);
    UserContext::set($ctx);
    return $ctx;
}

// Helper for tests: seed a verified non-admin and return their UserContext.
function test_seed_user(string $email = 'user@example.com', string $firstName = 'Regular'): UserContext {
    $st = pdo()->prepare(
        "INSERT INTO users (first_name, last_name, email, password_hash, is_admin, email_verified_at)
         VALUES (?, 'User', ?, 'hash', 0, NOW())"
    );
    $st->execute([$firstName, $email]);
    return new UserContext((int)pdo()->lastInsertId(), false);
}

// Helper for tests: a site plus one published puzzle for a user.
// Returns ['site_id', 'puzzle_id'].
function test_seed_site_with_puzzle(UserContext $owner, string $slugHint = 'eve'): array {
    $siteId = SiteManagement::createForUser($owner, $owner->id, $slugHint, SiteManagement::defaultTitleFor(ucfirst($slugHint)));
    $puzzleId = PuzzleManagement::create($owner, $owner->id, [
        'title' => 'The Ribbon Loop',
        'question_markdown' => 'How long is the ribbon?',
        'is_published' => true,
    ]);
    return ['site_id' => $siteId, 'puzzle_id' => $puzzleId];
}
