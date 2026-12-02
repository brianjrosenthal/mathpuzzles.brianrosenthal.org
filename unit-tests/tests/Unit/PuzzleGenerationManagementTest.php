<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The job bookkeeping around the "Write me a puzzle" button. The Python
 * script is replaced by a launcher that writes the result file itself.
 */
final class PuzzleGenerationManagementTest extends TestCase
{
    private UserContext $admin;
    private UserContext $eve;
    private string $dir;
    /** What the fake script should leave behind: a result array, or null for "still running". */
    private ?array $result;
    private array $launched = [];

    protected function setUp(): void
    {
        test_reset_all();
        $this->admin = test_seed_admin();
        $this->eve = test_seed_user('eve@example.com', 'Eve');
        test_seed_site_with_puzzle($this->eve, 'eve');
        $this->dir = sys_get_temp_dir() . '/puzzlegen-test-' . bin2hex(random_bytes(4));
        $this->result = ['ok' => true, 'checked' => true, 'puzzle' => $this->puzzle()];
        PuzzleGenerationManagement::setLauncherForTesting(function (array $job): void {
            $this->launched[] = $job;
            if ($this->result !== null) {
                file_put_contents($job['result'], json_encode($this->result));
            }
        }, $this->dir);
    }

    protected function tearDown(): void
    {
        PuzzleGenerationManagement::setLauncherForTesting(null);
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    private function puzzle(array $over = []): array
    {
        return $over + [
            'title' => 'The Three Coin Jars',
            'teaser' => 'Three jars, three labels, and every label is wrong.',
            'topics' => ['logic'],
            'difficulty' => 2,
            'question_markdown' => 'Which jar holds which coins?',
            'hint_markdown' => 'Start with the jar labelled mixed.',
            'solution_markdown' => 'The mixed jar holds only pennies.',
            'further_markdown' => '',
        ];
    }

    public function testAFinishedJobIsPublishedWithoutASolution(): void
    {
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '  magic   squares ');
        $job = PuzzleGenerationManagement::findById($id);
        $this->assertSame('running', $job['status']);
        $this->assertSame('magic squares', $job['requested_focus']);
        $this->assertSame($this->eve->id, (int)$job['requested_by_user_id']);

        $job = PuzzleGenerationManagement::refresh($this->eve, $id);
        $this->assertSame('done', $job['status']);
        $puzzle = PuzzleManagement::findById((int)$job['puzzle_id']);
        $this->assertSame('The Three Coin Jars', $puzzle['title']);
        $this->assertSame($this->eve->id, (int)$puzzle['user_id']);
        $this->assertSame(1, (int)$puzzle['is_published'], 'a written puzzle goes straight onto the site');
        $this->assertNotNull($puzzle['published_at']);
        $this->assertSame('', $puzzle['solution_markdown'], 'no solution is kept, even if the script sent one');
        $this->assertSame('Start with the jar labelled mixed.', $puzzle['hint_markdown']);
        $this->assertSame('logic', $puzzle['topics']);
        $this->assertSame(2, (int)$puzzle['difficulty']);

        $state = PuzzleGenerationManagement::statusFor($job);
        $this->assertSame('/eve/puzzles/the-three-coin-jars/', $state['redirect'], 'the waiting page moves on to the published puzzle');
        $this->assertSame('The Three Coin Jars', PuzzleManagement::listForUser($this->eve->id, false)[0]['title'], 'newest on the public site');

        $files = PuzzleGenerationManagement::jobFiles($id);
        $this->assertFileDoesNotExist($files['brief']);
        $this->assertFileDoesNotExist($files['result']);

        // Polling again changes nothing.
        $again = PuzzleGenerationManagement::refresh($this->eve, $id);
        $this->assertSame($job['puzzle_id'], $again['puzzle_id']);
        $this->assertCount(2, PuzzleManagement::listForUser($this->eve->id, true));

        // Once the puzzle has been deleted there is no page to go to.
        PuzzleManagement::delete($this->eve, (int)$puzzle['id']);
        $this->assertSame('/manage/?user_id=' . $this->eve->id, PuzzleGenerationManagement::statusFor(PuzzleGenerationManagement::findById($id))['redirect']);
    }

    public function testTheBriefingDescribesTheSiteAndItsEarlierPuzzles(): void
    {
        $this->result = null;
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, 'pizza');
        $brief = json_decode((string)file_get_contents($this->launched[0]['brief']), true);
        $this->assertSame("Eve's Math Puzzles", $brief['site_title']);
        $this->assertSame('Eve', $brief['author']);
        $this->assertSame('pizza', $brief['focus']);
        $this->assertSame('The Ribbon Loop', $brief['earlier'][0]['title']);
        $this->assertStringContainsString('How long is the ribbon?', $brief['recent'][0]);
        $this->assertSame($id, $this->launched[0]['id']);
    }

    public function testAFailureReportedByTheScriptIsShownAndMakesNoPuzzle(): void
    {
        $this->result = ['ok' => false, 'error' => 'The puzzle writer took too long. Please try again.'];
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
        $job = PuzzleGenerationManagement::refresh($this->eve, $id);
        $this->assertSame('failed', $job['status']);
        $this->assertNull($job['puzzle_id']);
        $state = PuzzleGenerationManagement::statusFor($job);
        $this->assertSame('The puzzle writer took too long. Please try again.', $state['message']);
        $this->assertNull($state['redirect']);
        $this->assertCount(1, PuzzleManagement::listForUser($this->eve->id, true));
    }

    public function testAResultThatCannotBeSavedFailsTheJob(): void
    {
        $this->result = ['ok' => true, 'puzzle' => $this->puzzle(['title' => '', 'question_markdown' => ''])];
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
        $this->assertSame('failed', PuzzleGenerationManagement::refresh($this->eve, $id)['status']);

        file_put_contents(PuzzleGenerationManagement::jobFiles($id)['result'], 'ignored: the job is closed');
        $this->result = null;
        $id2 = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
        file_put_contents(PuzzleGenerationManagement::jobFiles($id2)['result'], 'not json');
        $this->assertSame('failed', PuzzleGenerationManagement::refresh($this->eve, $id2)['status']);
    }

    public function testOnlyOneJobAtATimeAndAStaleOneIsGivenUpOn(): void
    {
        $this->result = null;
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
        $this->assertSame('running', PuzzleGenerationManagement::refresh($this->eve, $id)['status']);
        $this->assertSame($id, (int)PuzzleGenerationManagement::findRunningForUser($this->eve->id)['id']);
        try {
            PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
            $this->fail('a second job must wait for the first');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('already being written', $e->getMessage());
        }

        pdo()->exec('UPDATE puzzle_generations SET created_at = NOW() - INTERVAL 2 HOUR WHERE id = ' . $id);
        $job = PuzzleGenerationManagement::refresh($this->eve, $id);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString('too long', (string)$job['message']);
        $this->assertNull(PuzzleGenerationManagement::findRunningForUser($this->eve->id));
    }

    public function testDailyLimitPerSite(): void
    {
        $limit = PuzzleGenerationManagement::dailyLimit();
        for ($i = 0; $i < $limit; $i++) {
            $this->result['puzzle'] = $this->puzzle(['title' => 'Puzzle number ' . $i]);
            PuzzleGenerationManagement::refresh($this->eve, PuzzleGenerationManagement::start($this->eve, $this->eve->id, ''));
        }
        try {
            PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
            $this->fail('the daily limit must hold');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('limit', $e->getMessage());
        }
        // Yesterday's requests no longer count.
        pdo()->exec('UPDATE puzzle_generations SET created_at = NOW() - INTERVAL 25 HOUR');
        $this->assertGreaterThan(0, PuzzleGenerationManagement::start($this->eve, $this->eve->id, ''));
    }

    public function testOnlyTheOwnerOrAnAdminMayAskOrPoll(): void
    {
        $milton = test_seed_user('milton@example.com', 'Milton');
        foreach ([$milton, null] as $ctx) {
            try {
                PuzzleGenerationManagement::start($ctx, $this->eve->id, '');
                $this->fail('only the owner or an admin may ask for a puzzle');
            } catch (RuntimeException $e) {
                $this->assertSame([], $this->launched);
            }
        }

        $id = PuzzleGenerationManagement::start($this->admin, $this->eve->id, '');
        try {
            PuzzleGenerationManagement::refresh($milton, $id);
            $this->fail('another child must not be able to poll the job');
        } catch (RuntimeException $e) {
            $this->assertSame('running', PuzzleGenerationManagement::findById($id)['status']);
        }
        $job = PuzzleGenerationManagement::refresh($this->admin, $id);
        $this->assertSame('done', $job['status']);
        $this->assertSame($this->eve->id, (int)PuzzleManagement::findById((int)$job['puzzle_id'])['user_id'], 'the puzzle lands on the child\'s site');
    }

    public function testRejectsAnOverlongSubjectAndAUserWithoutASite(): void
    {
        try {
            PuzzleGenerationManagement::start($this->eve, $this->eve->id, str_repeat('x', PuzzleGenerationManagement::MAX_FOCUS_CHARS + 1));
            $this->fail('subject too long');
        } catch (InvalidArgumentException $e) {
            $this->assertSame([], $this->launched);
        }
        $this->expectException(InvalidArgumentException::class);
        PuzzleGenerationManagement::start($this->admin, $this->admin->id, '');
    }
}
