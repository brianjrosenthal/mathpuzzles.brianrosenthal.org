<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TeamManagementTest extends TestCase
{
    private UserContext $admin;
    private UserContext $eve;
    private UserContext $dean;
    private UserContext $nia;

    protected function setUp(): void
    {
        test_reset_all();
        $_SESSION = [];
        $this->admin = test_seed_admin();
        $this->eve = test_seed_user('eve@example.com', 'Eve');
        $this->dean = test_seed_user('dean@example.com', 'Dean');
        $this->nia = test_seed_user('nia@example.com', 'Nia');
        foreach ([$this->eve, $this->dean, $this->nia] as $u) {
            SiteManagement::createForUser($u, $u->id, 'site', 'Site');
        }
    }

    private function solve(UserContext $solver, UserContext $author, int $stars): void
    {
        static $n = 0;
        $id = PuzzleManagement::create($author, $author->id, [
            'title' => 'Puzzle ' . ++$n, 'question_markdown' => 'q', 'answer' => '1', 'difficulty' => $stars, 'is_published' => true,
        ]);
        PuzzleAnswerManagement::submit($solver, $id, '1');
    }

    public function testAnAdminMakesRenamesAndDeletesTeams(): void
    {
        $this->assertTrue(TeamManagement::isAvailable());
        $this->assertFalse(TeamManagement::hasTeams());

        $red = TeamManagement::create($this->admin, '  Red   Rockets ');
        $this->assertSame('Red Rockets', TeamManagement::findById($red)['name']);
        $this->assertTrue(TeamManagement::hasTeams());
        TeamManagement::rename($this->admin, $red, 'Red Comets');
        TeamManagement::rename($this->admin, $red, 'Red Comets');          // keeping its own name is fine
        $blue = TeamManagement::create($this->admin, 'Blue Whales');
        $this->assertSame(['Blue Whales', 'Red Comets'], array_column(TeamManagement::listTeams(), 'name'));

        foreach (['', '   ', 'Blue Whales', str_repeat('x', TeamManagement::MAX_NAME_CHARS + 1)] as $bad) {
            try {
                TeamManagement::create($this->admin, $bad);
                $this->fail("'$bad' should have been refused");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        try {
            TeamManagement::rename($this->admin, $red, 'Blue Whales');
            $this->fail('two teams cannot share a name');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Red Comets', TeamManagement::findById($red)['name']);
        }

        TeamManagement::setTeamForUser($this->admin, $this->eve->id, $blue);
        TeamManagement::delete($this->admin, $blue);
        $this->assertNull(TeamManagement::findById($blue));
        $this->assertSame([], TeamManagement::teamIdsByUser(), 'its people are simply in no team');
        $this->assertNotNull(UserManagement::findById($this->eve->id), 'and keep their accounts');
    }

    public function testOnlyAdminsChangeTeams(): void
    {
        $red = TeamManagement::create($this->admin, 'Red');
        foreach ([
            fn() => TeamManagement::create($this->eve, 'Mine'),
            fn() => TeamManagement::rename($this->eve, $red, 'Mine'),
            fn() => TeamManagement::delete($this->eve, $red),
            fn() => TeamManagement::setTeamForUser($this->eve, $this->eve->id, $red),
            fn() => TeamManagement::assignMany($this->eve, [$this->eve->id => $red]),
            fn() => TeamManagement::create(null, 'Nobody'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('only an admin may change teams');
            } catch (RuntimeException $e) {
                $this->assertSame('Admins only', $e->getMessage());
            }
        }
        $this->assertSame(['Red'], array_column(TeamManagement::listTeams(), 'name'));
        $this->assertSame([], TeamManagement::teamIdsByUser());
    }

    public function testAPersonIsInOneTeamAtATime(): void
    {
        $red = TeamManagement::create($this->admin, 'Red');
        $blue = TeamManagement::create($this->admin, 'Blue');

        TeamManagement::setTeamForUser($this->admin, $this->eve->id, $red);
        TeamManagement::setTeamForUser($this->admin, $this->eve->id, $blue);
        $this->assertSame([$this->eve->id => $blue], TeamManagement::teamIdsByUser());
        $this->assertSame([$this->eve->id => 'Blue'], TeamManagement::teamNamesByUser());

        // The grid on the admin page: only real changes count.
        $changed = TeamManagement::assignMany($this->admin, [$this->eve->id => (string)$blue, $this->dean->id => (string)$red, $this->nia->id => '0']);
        $this->assertSame(1, $changed, 'Eve stays, Nia was in no team already, Dean joins Red');
        $changed = TeamManagement::assignMany($this->admin, [$this->eve->id => '0', $this->dean->id => (string)$red]);
        $this->assertSame(1, $changed);
        $this->assertSame([$this->dean->id => $red], TeamManagement::teamIdsByUser());
        $this->assertSame(['Blue' => 0, 'Red' => 1], array_map('intval', array_column(TeamManagement::listTeams(), 'member_count', 'name')));

        $this->expectException(RuntimeException::class);
        TeamManagement::setTeamForUser($this->admin, $this->eve->id, 999999);
    }

    public function testATeamsPointsAreItsMembersPointsAddedUp(): void
    {
        $red = TeamManagement::create($this->admin, 'Red');
        $blue = TeamManagement::create($this->admin, 'Blue');
        $empty = TeamManagement::create($this->admin, 'Empty');
        TeamManagement::setTeamForUser($this->admin, $this->eve->id, $red);
        TeamManagement::setTeamForUser($this->admin, $this->dean->id, $red);
        TeamManagement::setTeamForUser($this->admin, $this->nia->id, $blue);
        TeamManagement::setTeamForUser($this->admin, $this->admin->id, $blue);    // no site, so no points to bring

        $this->solve($this->eve, $this->eve, 1);      // Eve 30 (her own)
        $this->solve($this->dean, $this->eve, 2);     // Dean 50, Eve +5
        $this->solve($this->nia, $this->dean, 3);     // Nia 70, Dean +5

        $individual = array_column(LeaderboardManagement::standings(), 'points', 'first_name');
        $this->assertSame(['Nia' => 70, 'Dean' => 55, 'Eve' => 35], $individual);

        $board = TeamManagement::standings();
        $this->assertSame(['Red', 'Blue', 'Empty'], array_column($board, 'name'));
        $this->assertSame([90, 70, 0], array_column($board, 'points'));
        $this->assertSame([1, 2, 3], array_column($board, 'rank'));
        $this->assertSame(['Dean' => 55, 'Eve' => 35], array_column($board[0]['members'], 'points', 'first_name'), 'best member first');
        $this->assertSame(['Nia' => 70, 'Admin' => 0], array_column($board[1]['members'], 'points', 'first_name'));
        $this->assertSame([], $board[2]['members']);
        $this->assertSame(2, $board[0]['solved']);

        // Moving someone moves their points with them.
        TeamManagement::setTeamForUser($this->admin, $this->nia->id, $empty);
        $board = array_column(TeamManagement::standings(), null, 'name');
        $this->assertSame(70, $board['Empty']['points']);
        $this->assertSame(0, $board['Blue']['points']);
        $this->assertSame(2, $board['Empty']['rank']);
        $this->assertSame(1, $board['Red']['rank']);

        // Two teams level on points share a rank.
        TeamManagement::setTeamForUser($this->admin, $this->eve->id, $blue);
        TeamManagement::setTeamForUser($this->admin, $this->dean->id, null);
        $board = array_column(TeamManagement::standings(), null, 'name');
        $this->assertSame([35, 0], [$board['Blue']['points'], $board['Red']['points']]);
        TeamManagement::setTeamForUser($this->admin, $this->nia->id, null);
        TeamManagement::setTeamForUser($this->admin, $this->eve->id, null);
        $this->assertSame([1, 1, 1], array_column(TeamManagement::standings(), 'rank'), 'all on zero');
    }
}
