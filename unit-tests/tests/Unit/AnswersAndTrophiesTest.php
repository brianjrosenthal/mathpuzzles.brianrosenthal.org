<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Answering puzzles (PuzzleAnswerManagement) and the trophies that follow (TrophyManagement). */
final class AnswersAndTrophiesTest extends TestCase
{
    private UserContext $admin;
    private UserContext $eve;
    private UserContext $dean;

    protected function setUp(): void
    {
        test_reset_all();
        $_SESSION = [];
        $this->admin = test_seed_admin();
        $this->eve = test_seed_user('eve@example.com', 'Eve');
        $this->dean = test_seed_user('dean@example.com', 'Dean');
        SiteManagement::createForUser($this->eve, $this->eve->id, 'eve', "Eve's Math Puzzles");
        SiteManagement::createForUser($this->dean, $this->dean->id, 'dean', "Dean's Math Puzzles");
    }

    private function puzzle(UserContext $owner, string $title, string $answer, bool $published = true): int
    {
        return PuzzleManagement::create($owner, $owner->id, [
            'title' => $title, 'question_markdown' => 'How many?', 'answer' => $answer, 'is_published' => $published,
        ]);
    }

    private function keys(array $trophies): array
    {
        return array_column($trophies, 'key');
    }

    public function testARightAnswerIsRecordedOnceAsSolvedHoweverOftenItIsGiven(): void
    {
        $id = $this->puzzle($this->eve, 'Penguins', '8');

        $wrong = PuzzleAnswerManagement::submit($this->dean, $id, '9');
        $this->assertFalse($wrong['correct']);
        $this->assertFalse(PuzzleAnswerManagement::hasSolved($this->dean->id, $id));
        $this->assertSame(0, PuzzleAnswerManagement::solverCount($id));

        $right = PuzzleAnswerManagement::submit($this->dean, $id, '  8   penguins ');
        $this->assertTrue($right['correct']);
        $this->assertTrue($right['first_time']);
        $this->assertSame(['solved_1', 'visited_1'], $this->keys($right['trophies']), 'a first solve, and it was on someone else\'s site');
        $this->assertTrue(PuzzleAnswerManagement::hasSolved($this->dean->id, $id));
        $this->assertSame([$id => true], PuzzleAnswerManagement::solvedPuzzleIds($this->dean->id));

        $again = PuzzleAnswerManagement::submit($this->dean, $id, 'eight');
        $this->assertTrue($again['correct']);
        $this->assertFalse($again['first_time'], 'solving it again is not a second solve');
        $this->assertSame([], $again['trophies']);
        $this->assertSame(1, PuzzleAnswerManagement::solverCount($id));
        $this->assertSame(1, TrophyManagement::countsFor($this->dean->id)['solved']);
    }

    public function testFractionsAndDecimalsAreTheSameAnswer(): void
    {
        $id = $this->puzzle($this->eve, 'Pizza', '3/4');
        foreach (['6/8', '0.75', '3/4 of the pizza'] as $typed) {
            $this->assertTrue(PuzzleAnswerManagement::submit($this->dean, $id, $typed)['correct'], $typed);
        }
        $this->assertFalse(PuzzleAnswerManagement::submit($this->dean, $id, '4/3')['correct']);
    }

    public function testWhatCannotBeAnswered(): void
    {
        $noAnswer = $this->puzzle($this->eve, 'No answer', '');
        $draft = $this->puzzle($this->eve, 'Draft', '8', false);
        $id = $this->puzzle($this->eve, 'Fine', '8');

        $this->assertFalse(PuzzleAnswerManagement::canBeAnswered(PuzzleManagement::findById($noAnswer)));
        foreach ([[$noAnswer, '8'], [$draft, '8'], [999999, '8'], [$id, '   '], [$id, str_repeat('8', 300)]] as [$puzzleId, $typed]) {
            try {
                PuzzleAnswerManagement::submit($this->dean, $puzzleId, $typed);
                $this->fail("puzzle $puzzleId / '$typed' should have been refused");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertTrue(PuzzleAnswerManagement::submit($this->eve, $draft, '8')['correct'], 'the owner may try their own draft');

        $this->expectException(RuntimeException::class);
        PuzzleAnswerManagement::submit(null, $id, '8');
    }

    public function testThePuzzleEditorRefusesAnAnswerThatCouldNeverBeChecked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->puzzle($this->eve, 'Bad', '???');
    }

    public function testExplanationsAreKeptWithRightAnswersNewestPerPerson(): void
    {
        $id = $this->puzzle($this->eve, 'Penguins', '8');
        PuzzleAnswerManagement::submit($this->dean, $id, '9', 'I guessed');
        $this->assertSame([], PuzzleAnswerManagement::explanationsFor($id), 'a wrong answer\'s explanation is not shown');

        PuzzleAnswerManagement::submit($this->dean, $id, '8', "I counted\r\nin twos");
        PuzzleAnswerManagement::submit($this->dean, $id, '8');                      // no explanation this time
        PuzzleAnswerManagement::submit($this->admin, $id, '8', '4 + 4');
        PuzzleAnswerManagement::submit($this->dean, $id, '8', 'I drew them <b>all</b>');

        $shown = PuzzleAnswerManagement::explanationsFor($id);
        $this->assertSame(['Dean', 'Admin'], array_column($shown, 'first_name'), 'one each, newest first');
        $this->assertSame('I drew them <b>all</b>', $shown[0]['explanation'], 'stored as typed; escaped when shown');
        $this->assertStringContainsString('&lt;b&gt;all&lt;/b&gt;', SiteUI::explanationsHtml($shown));

        $this->expectException(InvalidArgumentException::class);
        PuzzleAnswerManagement::submit($this->dean, $id, '8', str_repeat('x', PuzzleAnswerManagement::MAX_EXPLANATION + 1));
    }

    public function testPostingPuzzlesWinsTheFirstSecondAndFifthTrophies(): void
    {
        UserContext::set($this->eve);
        $this->puzzle($this->eve, 'Draft only', '1', false);
        $this->assertSame([], TrophyManagement::wonBy($this->eve->id), 'a draft is not a posted puzzle');

        $this->puzzle($this->eve, 'One', '1');
        $this->assertSame(['posted_1'], array_keys(TrophyManagement::wonBy($this->eve->id)));
        $this->assertSame(['posted_1'], $this->keys(TrophyManagement::takeFlash()), 'remembered for the next page to celebrate');
        $this->assertSame([], TrophyManagement::takeFlash(), 'and only once');

        $this->puzzle($this->eve, 'Two', '2');
        $this->assertSame(['posted_2'], $this->keys(TrophyManagement::takeFlash()));
        $this->puzzle($this->eve, 'Three', '3');
        $this->puzzle($this->eve, 'Four', '4');
        $this->assertSame([], TrophyManagement::takeFlash());
        $five = $this->puzzle($this->eve, 'Five', '5');
        $this->assertSame(['posted_5'], $this->keys(TrophyManagement::takeFlash()));

        // A trophy once won is kept, and is not won twice.
        PuzzleManagement::setPublished($this->eve, $five, false);
        PuzzleManagement::setPublished($this->eve, $five, true);
        $this->assertSame(['posted_1', 'posted_2', 'posted_5'], array_keys(TrophyManagement::wonBy($this->eve->id)));
        $this->assertSame([], TrophyManagement::takeFlash());
    }

    public function testPublishingADraftLaterWinsTheTrophyThen(): void
    {
        UserContext::set($this->eve);
        $id = $this->puzzle($this->eve, 'Later', '1', false);
        PuzzleManagement::setPublished($this->eve, $id, true);
        $this->assertSame(['posted_1'], $this->keys(TrophyManagement::takeFlash()));
    }

    public function testAnAdminPublishingForAChildDoesNotCelebrateOnTheAdminsScreen(): void
    {
        UserContext::set($this->admin);
        PuzzleManagement::create($this->admin, $this->eve->id, ['title' => 'For Eve', 'question_markdown' => 'q', 'is_published' => true]);
        $this->assertArrayHasKey('posted_1', TrophyManagement::wonBy($this->eve->id), 'the child still wins it');
        $this->assertSame([], TrophyManagement::takeFlash());
    }

    public function testTheShelfListsEveryTrophyWithProgress(): void
    {
        $a = $this->puzzle($this->eve, 'A', '1');
        $b = $this->puzzle($this->eve, 'B', '2');
        PuzzleAnswerManagement::submit($this->dean, $a, '1');
        PuzzleAnswerManagement::submit($this->dean, $b, '2');

        $shelf = array_column(TrophyManagement::shelfFor($this->dean->id), null, 'key');
        $this->assertCount(count(TrophyManagement::TROPHIES), $shelf);
        $this->assertTrue($shelf['solved_1']['won']);
        $this->assertFalse($shelf['solved_5']['won']);
        $this->assertSame(2, $shelf['solved_5']['progress']);
        $this->assertSame(5, $shelf['solved_5']['needs']);
        $this->assertSame(0, $shelf['posted_1']['progress']);

        $this->assertEquals([$this->dean->id => 2, $this->eve->id => 2], TrophyManagement::countsWonByUsers([$this->dean->id, $this->eve->id, $this->admin->id]), 'someone with none is left out');
    }

    public function testAwardCatchesUpOnTrophiesEarnedBeforeTrophiesExisted(): void
    {
        $this->puzzle($this->eve, 'A', '1');
        $this->puzzle($this->eve, 'B', '2');
        pdo()->exec('DELETE FROM user_trophies');
        $this->assertSame(['posted_1', 'posted_2'], $this->keys(TrophyManagement::award($this->eve, $this->eve->id)));
        $this->assertSame([], TrophyManagement::award($this->eve, $this->eve->id));
    }

    public function testSolvingSomeoneElsesPuzzleWinsItsOwnTrophyAndYourOwnPuzzlesDoNotCount(): void
    {
        $mine = $this->puzzle($this->dean, 'Dean\'s own', '1');
        $own = PuzzleAnswerManagement::submit($this->dean, $mine, '1');
        $this->assertSame(['solved_1'], $this->keys($own['trophies']), 'solving your own puzzle is a solve, but not a visit');
        $this->assertSame(0, TrophyManagement::countsFor($this->dean->id)['visited']);

        $theirs = [];
        foreach (range(1, 5) as $n) {
            $theirs[] = $this->puzzle($this->eve, 'Eve ' . $n, (string)$n);
        }
        $first = PuzzleAnswerManagement::submit($this->dean, $theirs[0], '1');
        $this->assertSame(['visited_1'], $this->keys($first['trophies']));
        PuzzleAnswerManagement::submit($this->dean, $theirs[0], '1');          // the same puzzle again is not another visit
        foreach ([1, 2, 3] as $i) {
            PuzzleAnswerManagement::submit($this->dean, $theirs[$i], (string)($i + 1));
        }
        $this->assertSame(4, TrophyManagement::countsFor($this->dean->id)['visited']);
        $this->assertSame(5, TrophyManagement::countsFor($this->dean->id)['solved'], 'his own puzzle counts as a solve');
        $fifth = PuzzleAnswerManagement::submit($this->dean, $theirs[4], '5');
        $this->assertSame(['visited_5'], $this->keys($fifth['trophies']), 'the fifth of other people\'s');
    }
}
