<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class LeaderboardManagementTest extends TestCase
{
    private UserContext $eve;
    private UserContext $dean;
    private UserContext $nia;

    protected function setUp(): void
    {
        test_reset_all();
        $_SESSION = [];
        $admin = test_seed_admin();                       // no site: never on the board
        $this->eve = test_seed_user('eve@example.com', 'Eve');
        $this->dean = test_seed_user('dean@example.com', 'Dean');
        $this->nia = test_seed_user('nia@example.com', 'Nia');
        foreach ([$this->eve, $this->dean, $this->nia] as $u) {
            SiteManagement::createForUser($u, $u->id, 'site', 'Site');
        }
    }

    private function puzzle(UserContext $owner, string $title, int $stars, string $answer = '1'): int
    {
        return PuzzleManagement::create($owner, $owner->id, [
            'title' => $title, 'question_markdown' => 'q', 'answer' => $answer, 'difficulty' => $stars, 'is_published' => true,
        ]);
    }

    private function board(): array
    {
        return array_column(LeaderboardManagement::standings(), null, 'first_name');
    }

    public function testEveryoneWithAPublicSiteIsListedEvenWithNoPoints(): void
    {
        $board = LeaderboardManagement::standings();
        $this->assertSame(['Dean', 'Eve', 'Nia'], array_column($board, 'first_name'), 'alphabetical while nobody has points; the admin has no site');
        $this->assertSame([1, 1, 1], array_column($board, 'rank'), 'all tied');
        $this->assertSame([0, 0, 0], array_column($board, 'points'));

        SiteManagement::updateSiteContent($this->nia, (int)SiteManagement::findByUserId($this->nia->id)['id'], ['is_public' => false]);
        $this->assertSame(['Dean', 'Eve'], array_column(LeaderboardManagement::standings(), 'first_name'), 'a hidden site is not shown');
    }

    public function testPointsForSolvingPuzzlesOnAnySiteByDifficultyAndForBeingSolved(): void
    {
        $easy = $this->puzzle($this->eve, 'Easy', 1);
        $hard = $this->puzzle($this->eve, 'Hard', 3);
        $deans = $this->puzzle($this->dean, 'Deans', 2);

        PuzzleAnswerManagement::submit($this->dean, $easy, '1');     // Dean +10, Eve +5
        PuzzleAnswerManagement::submit($this->dean, $hard, '1');     // Dean +200, Eve +5
        PuzzleAnswerManagement::submit($this->dean, $hard, 'one');   // again: nothing more
        PuzzleAnswerManagement::submit($this->dean, $hard, '7');     // a wrong try: nothing
        PuzzleAnswerManagement::submit($this->dean, $deans, '1');    // his own puzzle: Dean +50, no author bonus
        PuzzleAnswerManagement::submit($this->nia, $deans, '1');     // Nia +50, Dean +5
        PuzzleAnswerManagement::submit($this->nia, $easy, '2');      // wrong: nothing
        PuzzleAnswerManagement::submit($this->eve, $easy, '1');      // her own: Eve +10

        $board = $this->board();
        $this->assertSame(265, $board['Dean']['points'], '10 + 200 + 50 for his own + 5 from Nia');
        $this->assertSame(3, $board['Dean']['solved'], 'his own puzzle counts as solved');
        $this->assertSame(1, $board['Dean']['solved_by_others'], 'solving your own is not being solved by someone else');
        $this->assertSame(50, $board['Nia']['points']);
        $this->assertSame(20, $board['Eve']['points'], '10 for her own + 5 + 5 from Dean');
        $this->assertSame(2, $board['Eve']['solved_by_others']);

        $this->assertSame(['Dean', 'Nia', 'Eve'], array_column(LeaderboardManagement::standings(), 'first_name'));
        $this->assertSame([1, 2, 3], array_column(LeaderboardManagement::standings(), 'rank'));
        $this->assertGreaterThan(0, $board['Dean']['trophies']);
    }

    public function testSomeoneWhoOnlySolvesTheirOwnPuzzlesStillScores(): void
    {
        $a = $this->puzzle($this->eve, 'A', 1);
        $b = $this->puzzle($this->eve, 'B', 2);
        PuzzleAnswerManagement::submit($this->eve, $a, '1');
        PuzzleAnswerManagement::submit($this->eve, $b, '1');
        $this->assertSame(60, $this->board()['Eve']['points']);
        $this->assertSame(2, $this->board()['Eve']['solved']);
    }

    public function testTiesShareARankAndDeletingAPuzzleTakesItsPointsAway(): void
    {
        $a = $this->puzzle($this->eve, 'A', 2);
        PuzzleAnswerManagement::submit($this->dean, $a, '1');
        PuzzleAnswerManagement::submit($this->nia, $a, '1');
        $standings = LeaderboardManagement::standings();
        $this->assertSame(['Dean' => 50, 'Nia' => 50, 'Eve' => 10], array_column($standings, 'points', 'first_name'));
        $this->assertSame([1, 1, 3], array_column($standings, 'rank'), 'two firsts, then third');

        PuzzleManagement::delete($this->eve, $a);
        $this->assertSame([0, 0, 0], array_column(LeaderboardManagement::standings(), 'points'));
    }

    public function testAPuzzleIsWorthTenFiftyOrTwoHundredPoints(): void
    {
        $this->assertSame(10, LeaderboardManagement::pointsFor(['difficulty' => 1]));
        $this->assertSame(50, LeaderboardManagement::pointsFor(['difficulty' => 2]));
        $this->assertSame(200, LeaderboardManagement::pointsFor(['difficulty' => 3]));
    }

    public function testZeroingThePointsStartsANewRoundWithoutDeletingAnything(): void
    {
        $old = $this->puzzle($this->eve, 'Old', 2);
        PuzzleAnswerManagement::submit($this->dean, $old, '1');
        pdo()->exec('UPDATE puzzle_answers SET created_at = NOW() - INTERVAL 1 DAY');
        $this->assertSame(50, $this->board()['Dean']['points']);
        $this->assertSame('', LeaderboardManagement::pointsResetAt());

        try {
            LeaderboardManagement::resetPoints($this->dean);
            $this->fail('only an admin may zero the points');
        } catch (RuntimeException $e) {
            $this->assertSame(50, $this->board()['Dean']['points']);
        }

        LeaderboardManagement::resetPoints(new UserContext(1, true));
        $this->assertNotSame('', LeaderboardManagement::pointsResetAt());
        $board = $this->board();
        $this->assertSame([0, 0, 0], array_column(LeaderboardManagement::standings(), 'points'), 'everyone back to zero');
        $this->assertSame(0, $board['Dean']['solved']);
        $this->assertSame(0, $board['Eve']['solved_by_others'], 'the author bonus goes too');

        // Nothing was deleted.
        $this->assertTrue(PuzzleAnswerManagement::hasSolved($this->dean->id, $old));
        $this->assertGreaterThan(0, $board['Dean']['trophies']);

        // Solving the old puzzle again earns nothing; a new one counts.
        PuzzleAnswerManagement::submit($this->dean, $old, '1');
        $this->assertSame(0, $this->board()['Dean']['points']);
        $new = $this->puzzle($this->eve, 'New', 3);
        PuzzleAnswerManagement::submit($this->dean, $new, '1');
        PuzzleAnswerManagement::submit($this->nia, $old, '1');      // Nia had never solved the old one: it counts for her
        $board = $this->board();
        $this->assertSame(200, $board['Dean']['points']);
        $this->assertSame(50, $board['Nia']['points']);
        $this->assertSame(10, $board['Eve']['points'], '5 for each of the two new solves of her puzzles');
    }

    public function testTeamsStartOverWithThePoints(): void
    {
        $admin = new UserContext(1, true);
        $red = TeamManagement::create($admin, 'Red');
        TeamManagement::setTeamForUser($admin, $this->dean->id, $red);
        PuzzleAnswerManagement::submit($this->dean, $this->puzzle($this->eve, 'P', 3), '1');
        pdo()->exec('UPDATE puzzle_answers SET created_at = NOW() - INTERVAL 1 DAY');
        $this->assertSame(200, TeamManagement::standings()[0]['points']);

        LeaderboardManagement::resetPoints($admin);
        $this->assertSame(0, TeamManagement::standings()[0]['points']);
        $this->assertSame([$this->dean->id => $red], TeamManagement::teamIdsByUser(), 'the teams themselves are untouched');
    }
}
