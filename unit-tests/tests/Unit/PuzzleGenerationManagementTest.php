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
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '  magic   squares ', 'hard', 'puzzles');
        $job = PuzzleGenerationManagement::findById($id);
        $this->assertSame('running', $job['status']);
        $this->assertSame('Hard · Puzzles · magic squares', $job['requested_focus'], 'what the waiting page shows back');
        $this->assertSame($this->eve->id, (int)$job['requested_by_user_id']);

        $job = PuzzleGenerationManagement::refresh($this->eve, $id);
        $this->assertSame('done', $job['status']);
        $puzzle = PuzzleManagement::findById((int)$job['puzzle_id']);
        $this->assertSame('The Three Coin Jars', $puzzle['title']);
        $this->assertSame($this->eve->id, (int)$puzzle['user_id']);
        $this->assertSame(1, (int)$puzzle['is_published'], 'a written puzzle goes straight onto the site');
        $this->assertNotNull($puzzle['published_at']);
        $this->assertSame('', $puzzle['solution_markdown'], 'no solution is kept, even if the script sent one');
        $this->assertSame('', $puzzle['hint_markdown'], 'nor a hint: puzzles no longer have them');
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
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, 'pizza', 'easy', 'fractions');
        $brief = json_decode((string)file_get_contents($this->launched[0]['brief']), true);
        $this->assertSame("Eve's Math Puzzles", $brief['site_title']);
        $this->assertSame('Eve', $brief['author']);
        $this->assertSame('pizza', $brief['focus']);
        $this->assertSame('easy', $brief['level']);
        $this->assertSame('Fractions', $brief['topic']);
        $this->assertSame('fractions', $brief['topic_tag']);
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

    public function testLevelDefaultsToMediumAndSurpriseMePicksATopicThatFits(): void
    {
        $this->result = null;
        PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
        $brief = json_decode((string)file_get_contents($this->launched[0]['brief']), true);
        $this->assertSame('medium', $brief['level']);
        $this->assertContains($brief['topic'], array_column(PuzzleGenerationManagement::TOPICS, 'label'), 'a topic was chosen for the writer');
        $this->assertStringStartsWith('Medium · ' . $brief['topic'], PuzzleGenerationManagement::findById($this->launched[0]['id'])['requested_focus']);

        // Work problems are never offered at the easy level, however often chance is asked.
        for ($i = 0; $i < 60; $i++) {
            $this->assertNotSame('work', PuzzleGenerationManagement::pickTopic($this->eve->id, 'easy'));
        }
        $this->assertTrue(PuzzleGenerationManagement::topicFitsLevel('work', 'medium'));
        $this->assertFalse(PuzzleGenerationManagement::topicFitsLevel('work', 'easy'));
        $this->assertTrue(PuzzleGenerationManagement::topicFitsLevel('fractions', 'easy'));
    }

    public function testSurpriseMeAvoidsTheTopicsOfTheSitesRecentPuzzles(): void
    {
        $used = [];
        foreach (array_slice(array_keys(PuzzleGenerationManagement::TOPICS), 0, 6) as $key) {
            $tag = PuzzleGenerationManagement::TOPICS[$key]['tag'];
            $used[] = $key;
            PuzzleManagement::create($this->eve, $this->eve->id, ['title' => 'On ' . $tag, 'question_markdown' => 'q', 'topics' => $tag]);
        }
        for ($i = 0; $i < 60; $i++) {
            $this->assertNotContains(PuzzleGenerationManagement::pickTopic($this->eve->id, 'hard'), $used);
        }
    }

    public function testRefusesAnUnknownLevelOrTopicAndWorkProblemsAtEasy(): void
    {
        foreach ([['impossible', ''], ['easy', 'knitting'], ['easy', 'work']] as [$level, $topic]) {
            try {
                PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', $level, $topic);
                $this->fail("level '$level' / topic '$topic' should have been refused");
            } catch (InvalidArgumentException $e) {
                $this->assertSame([], $this->launched);
            }
        }
        $this->result = null;
        $this->assertGreaterThan(0, PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', 'medium', 'work'));
    }

    /** A process id that is certainly not running. */
    private function deadPid(): int
    {
        $pid = 4000000;
        while (function_exists('posix_kill') && @posix_kill($pid, 0)) {
            $pid++;
        }
        return $pid;
    }

    public function testAJobWhoseProcessDiesIsStartedAgainOnceThenGivenUpOn(): void
    {
        $this->result = null;                                  // the script never leaves a result
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', 'hard', 'cryptarithms');
        $files = PuzzleGenerationManagement::jobFiles($id);
        $this->assertCount(1, $this->launched);

        // It said which process it was, and that process is gone.
        file_put_contents($files['pid'], (string)$this->deadPid());
        $this->assertSame('running', PuzzleGenerationManagement::refresh($this->eve, $id)['status']);
        $this->assertCount(1, $this->launched, 'not within the first seconds: its result may still be arriving');

        pdo()->exec('UPDATE puzzle_generations SET created_at = NOW() - INTERVAL 1 MINUTE WHERE id = ' . $id);
        $this->assertSame('running', PuzzleGenerationManagement::refresh($this->eve, $id)['status']);
        $this->assertCount(2, $this->launched, 'started again, with the same briefing');
        $this->assertSame($files['brief'], $this->launched[1]['brief']);
        $this->assertFileDoesNotExist($files['pid']);
        $this->assertStringContainsString('starting again', (string)file_get_contents($files['log']));

        // Polling while the new process has not announced itself does nothing more.
        PuzzleGenerationManagement::refresh($this->eve, $id);
        $this->assertCount(2, $this->launched);

        // The second one dies too: the job fails, and its owner can ask again at once.
        file_put_contents($files['pid'], (string)$this->deadPid());
        $job = PuzzleGenerationManagement::refresh($this->eve, $id);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString('stopped before it finished', (string)$job['message']);
        $this->assertCount(2, $this->launched);
        $this->assertNull(PuzzleGenerationManagement::findRunningForUser($this->eve->id));
        $this->assertGreaterThan(0, PuzzleGenerationManagement::start($this->eve, $this->eve->id, ''));
    }

    public function testARestartedJobThatFinishesIsPublishedAsUsual(): void
    {
        $this->result = null;
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
        $files = PuzzleGenerationManagement::jobFiles($id);
        file_put_contents($files['pid'], (string)$this->deadPid());
        pdo()->exec('UPDATE puzzle_generations SET created_at = NOW() - INTERVAL 1 MINUTE WHERE id = ' . $id);

        $this->result = ['ok' => true, 'checked' => true, 'puzzle' => $this->puzzle()];   // the second attempt works
        PuzzleGenerationManagement::refresh($this->eve, $id);
        $job = PuzzleGenerationManagement::refresh($this->eve, $id);
        $this->assertSame('done', $job['status']);
        $this->assertNotNull($job['puzzle_id']);
        foreach (['brief', 'result', 'pid', 'attempt'] as $file) {
            $this->assertFileDoesNotExist($files[$file]);
        }
    }

    public function testAJobWithALiveProcessIsLeftAlone(): void
    {
        $this->result = null;
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '');
        // This test's own process stands in for the script: alive, but not the script.
        file_put_contents(PuzzleGenerationManagement::jobFiles($id)['pid'], '1');
        pdo()->exec('UPDATE puzzle_generations SET created_at = NOW() - INTERVAL 1 MINUTE WHERE id = ' . $id);
        $this->assertSame('running', PuzzleGenerationManagement::refresh($this->eve, $id)['status']);
        $this->assertCount(1, $this->launched, 'no process id worth trusting, so nothing is restarted');
    }

    public function testTheOwnerOrAnAdminCanCancelAJobAndTheListShowsIt(): void
    {
        $this->result = null;
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', 'easy', 'fractions');
        file_put_contents(PuzzleGenerationManagement::jobFiles($id)['log'], "16:13:39 using the Claude API\nkey sk-ant-api03-SECRETsecret\n");
        $this->assertStringContainsString('using the Claude API', PuzzleGenerationManagement::logTail($id));
        $this->assertStringNotContainsString('SECRETsecret', PuzzleGenerationManagement::logTail($id));

        $milton = test_seed_user('milton@example.com', 'Milton');
        try {
            PuzzleGenerationManagement::cancel($milton, $id);
            $this->fail('another child must not cancel it');
        } catch (RuntimeException $e) {
            $this->assertSame('running', PuzzleGenerationManagement::findById($id)['status']);
        }

        PuzzleGenerationManagement::cancel($this->eve, $id);
        $job = PuzzleGenerationManagement::findById($id);
        $this->assertSame('failed', $job['status']);
        $this->assertSame('This puzzle was cancelled.', $job['message']);
        PuzzleGenerationManagement::cancel($this->admin, $id);          // already over: nothing happens
        $this->assertNotSame('', PuzzleGenerationManagement::logTail($id), 'the log of a failed job is kept');

        $recent = PuzzleGenerationManagement::listRecent(5);
        $this->assertSame([$id, 'Eve', 'failed', 'Easy · Fractions'], [(int)$recent[0]['id'], $recent[0]['first_name'], $recent[0]['status'], $recent[0]['requested_focus']]);
    }

    public function testPuzzlesAreWrittenForTheSiteOwnersGrade(): void
    {
        $this->result = null;
        // Fourth grade, the default: the child picks from the topic list.
        PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', 'easy', 'fractions');
        $brief = json_decode((string)file_get_contents($this->launched[0]['brief']), true);
        $this->assertSame(4, $brief['grade']);
        $this->assertTrue(PuzzleGenerationManagement::gradeChoosesTopic(4));
        PuzzleGenerationManagement::cancel($this->eve, $this->launched[0]['id']);

        // First grade: an area is picked for them from the first-grade list.
        UserManagement::setGrade($this->admin, $this->eve->id, 1);
        $this->assertSame(1, PuzzleGenerationManagement::gradeForUser($this->eve->id));
        $this->assertFalse(PuzzleGenerationManagement::gradeChoosesTopic(1));
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', 'easy');
        $brief = json_decode((string)file_get_contents($this->launched[1]['brief']), true);
        $this->assertSame(1, $brief['grade']);
        $this->assertContains($brief['topic'], array_column(PuzzleGenerationManagement::GRADE_1_TOPICS, 'label'));
        $this->assertNotContains($brief['topic'], ['Fractions', 'Decimals', 'Work problems'], 'nothing from the fourth-grade list');
        $this->assertStringStartsWith('Easy · ' . $brief['topic'], PuzzleGenerationManagement::findById($id)['requested_focus']);
        PuzzleGenerationManagement::cancel($this->eve, $id);
        try {
            PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', 'easy', 'fractions');
            $this->fail('a fourth-grade topic is not offered to a first grader');
        } catch (InvalidArgumentException $e) {
            $this->assertCount(2, $this->launched);
        }
        $this->assertGreaterThan(0, PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', 'medium', 'balance'));
        PuzzleGenerationManagement::cancel($this->eve, $this->launched[2]['id']);

        // Seventh grade: no list; the writer chooses.
        UserManagement::setGrade($this->admin, $this->eve->id, 7);
        $this->assertSame([], PuzzleGenerationManagement::topicsForGrade(7));
        $this->assertSame('', PuzzleGenerationManagement::pickTopic($this->eve->id, 'hard'));
        $id = PuzzleGenerationManagement::start($this->eve, $this->eve->id, '', 'hard');
        $brief = json_decode((string)file_get_contents($this->launched[3]['brief']), true);
        $this->assertSame([7, '', ''], [$brief['grade'], $brief['topic'], $brief['topic_tag']]);
        $this->assertSame('Hard · 7th grade puzzle', PuzzleGenerationManagement::findById($id)['requested_focus']);
    }

    public function testAnotherPuzzleLikeThisOneTakesItsLevelAndTopicAndLandsOnTheAskersSite(): void
    {
        $this->result = null;
        $dean = test_seed_user('dean@example.com', 'Dean');
        SiteManagement::createForUser($dean, $dean->id, 'dean', "Dean's Math Puzzles");
        $model = PuzzleManagement::create($this->eve, $this->eve->id, [
            'title' => 'The Skipping Challenge', 'question_markdown' => 'Eve skips 12 times on Monday. **How many by Friday?**',
            'answer' => '60', 'topics' => 'sequences, patterns', 'difficulty' => 3, 'is_published' => true,
        ]);

        $id = PuzzleGenerationManagement::startLike($dean, $dean->id, $model);
        $job = PuzzleGenerationManagement::findById($id);
        $this->assertSame($dean->id, (int)$job['user_id'], 'the new puzzle is for the asker\'s own site');
        $this->assertSame('Hard · Arithmetic sequences · like "The Skipping Challenge"', $job['requested_focus']);

        $brief = json_decode((string)file_get_contents($this->launched[0]['brief']), true);
        $this->assertSame(['hard', 'Arithmetic sequences', 'sequences'], [$brief['level'], $brief['topic'], $brief['topic_tag']]);
        $this->assertSame("Dean's Math Puzzles", $brief['site_title']);
        $this->assertStringContainsString('Eve skips 12 times on Monday', $brief['like']);
        $this->assertStringContainsString('# The Skipping Challenge', $brief['like']);
        $this->assertStringNotContainsString('60', $brief['like'], 'the model\'s answer is not handed over');
        PuzzleGenerationManagement::cancel($dean, $id);

        // A topic that is not on the asker's grade's list is kept as the model has it.
        $odd = PuzzleManagement::create($this->eve, $this->eve->id, [
            'title' => 'Odd one', 'question_markdown' => 'q', 'answer' => '1', 'topics' => 'knights and knaves', 'difficulty' => 1, 'is_published' => true,
        ]);
        $id = PuzzleGenerationManagement::startLike($dean, $dean->id, $odd);
        $brief = json_decode((string)file_get_contents($this->launched[1]['brief']), true);
        $this->assertSame(['easy', 'knights and knaves', 'knights and knaves'], [$brief['level'], $brief['topic'], $brief['topic_tag']]);
        PuzzleGenerationManagement::cancel($dean, $id);

        // A draft on someone else's site, or one that is not there, cannot be the model.
        $draft = PuzzleManagement::create($this->eve, $this->eve->id, ['title' => 'Draft', 'question_markdown' => 'q', 'answer' => '1']);
        foreach ([$draft, 999999] as $bad) {
            try {
                PuzzleGenerationManagement::startLike($dean, $dean->id, $bad);
                $this->fail('puzzle ' . $bad . ' should not be usable as a model');
            } catch (InvalidArgumentException $e) {
                $this->assertCount(2, $this->launched);
            }
        }
        $this->assertGreaterThan(0, PuzzleGenerationManagement::startLike($this->eve, $this->eve->id, $draft), 'its owner may');
    }
}
