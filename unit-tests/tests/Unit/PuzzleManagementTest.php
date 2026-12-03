<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PuzzleManagementTest extends TestCase
{
    private UserContext $admin;
    private UserContext $eve;

    protected function setUp(): void
    {
        test_reset_all();
        $this->admin = test_seed_admin();
        $this->eve = test_seed_user('eve@example.com', 'Eve');
    }

    private function create(array $data = [], ?UserContext $as = null): int
    {
        return PuzzleManagement::create($as ?? $this->eve, $this->eve->id, $data + [
            'title' => 'The Ribbon Loop',
            'question_markdown' => 'How long is the ribbon?',
        ]);
    }

    public function testCreateStoresADraftWithDefaultsAndASlugFromTheTitle(): void
    {
        $id = $this->create(['topics' => ' Patterns, strategy ,patterns', 'teaser' => "  Two\n lines  "]);
        $p = PuzzleManagement::findById($id);
        $this->assertSame('the-ribbon-loop', $p['slug']);
        $this->assertSame('patterns,strategy', $p['topics'], 'lowercased, trimmed, de-duplicated');
        $this->assertSame(['patterns', 'strategy'], PuzzleManagement::topicsOf($p));
        $this->assertSame('Two lines', $p['teaser']);
        $this->assertSame(1, (int)$p['difficulty']);
        $this->assertSame('', $p['hint_markdown']);
        $this->assertSame(0, (int)$p['is_published']);
        $this->assertNull($p['published_at']);
        $this->assertSame($id, (int)PuzzleManagement::findBySlug($this->eve->id, 'the-ribbon-loop')['id']);
    }

    public function testSameTitleGetsASuffixedSlugButOnlyWithinOneUser(): void
    {
        $this->create();
        $second = $this->create();
        $this->assertSame('the-ribbon-loop-2', PuzzleManagement::findById($second)['slug']);

        $milton = test_seed_user('milton@example.com', 'Milton');
        $other = PuzzleManagement::create($milton, $milton->id, ['title' => 'The Ribbon Loop', 'question_markdown' => '?']);
        $this->assertSame('the-ribbon-loop', PuzzleManagement::findById($other)['slug']);
    }

    public function testOnlyTheOwnerOrAnAdminMayWrite(): void
    {
        $id = $this->create([], $this->admin);
        $stranger = test_seed_user('stranger@example.com');
        foreach ([
            fn() => PuzzleManagement::create($stranger, $this->eve->id, ['title' => 'X', 'question_markdown' => '?']),
            fn() => PuzzleManagement::update($stranger, $id, ['title' => 'Hijacked']),
            fn() => PuzzleManagement::setPublished($stranger, $id, true),
            fn() => PuzzleManagement::delete($stranger, $id),
            fn() => PuzzleManagement::update(null, $id, ['title' => 'Anonymous']),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('expected a refusal');
            } catch (RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame('The Ribbon Loop', PuzzleManagement::findById($id)['title']);
    }

    public function testValidationExplainsWhatIsWrong(): void
    {
        foreach ([
            [['title' => '  '], 'title'],
            [['question_markdown' => " \n "], 'puzzle'],
            [['difficulty' => 4], 'Difficulty'],
            [['topics' => 'a, b, c, d'], 'at most 3'],
            [['topics' => 'fun!'], 'letters'],
            [['slug' => 'Not Valid'], 'lowercase'],
            [['teaser' => str_repeat('x', 256)], 'teaser'],
        ] as [$data, $expected]) {
            try {
                $this->create($data);
                $this->fail('expected rejection of ' . json_encode($data));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->create(['slug' => 'taken']);
        $this->expectException(InvalidArgumentException::class);
        $this->create(['slug' => 'taken']);
    }

    public function testUpdateChangesOnlyTheGivenFieldsAndKeepsItsOwnSlug(): void
    {
        $id = $this->create(['hint_markdown' => 'Draw it.', 'topics' => 'shapes']);
        PuzzleManagement::update($this->admin, $id, ['title' => 'The Ribbon Knot', 'difficulty' => 3, 'slug' => 'the-ribbon-loop']);
        $p = PuzzleManagement::findById($id);
        $this->assertSame('The Ribbon Knot', $p['title']);
        $this->assertSame(3, (int)$p['difficulty']);
        $this->assertSame('the-ribbon-loop', $p['slug'], 'the URL name does not follow a new title');
        $this->assertSame('Draw it.', $p['hint_markdown']);
        $this->assertSame('shapes', $p['topics']);
    }

    public function testPublishingStampsTheTimeOnceAndUnpublishingKeepsIt(): void
    {
        $id = $this->create();
        PuzzleManagement::setPublished($this->eve, $id, true);
        $first = PuzzleManagement::findById($id)['published_at'];
        $this->assertNotNull($first);

        pdo()->exec("UPDATE puzzles SET published_at = '2026-01-02 03:04:05' WHERE id = " . $id);
        PuzzleManagement::setPublished($this->eve, $id, false);
        PuzzleManagement::setPublished($this->eve, $id, true);
        $p = PuzzleManagement::findById($id);
        $this->assertSame(1, (int)$p['is_published']);
        $this->assertSame('2026-01-02 03:04:05', $p['published_at'], 'republishing keeps the puzzle\'s place in the list');
    }

    public function testListIsNewestFirstWithDraftsOnTopOnlyForTheOwner(): void
    {
        $old = $this->create(['title' => 'Old', 'is_published' => true, 'published_at' => '2026-11-01 10:00:00']);
        $new = $this->create(['title' => 'New', 'is_published' => true, 'published_at' => '2026-11-20 10:00:00']);
        $draft = $this->create(['title' => 'Draft']);

        $this->assertSame([$new, $old], array_map('intval', array_column(PuzzleManagement::listForUser($this->eve->id, false), 'id')));
        $this->assertSame([$draft, $new, $old], array_map('intval', array_column(PuzzleManagement::listForUser($this->eve->id, true), 'id')));

        $around = PuzzleManagement::neighbors(PuzzleManagement::findById($new), false);
        $this->assertNull($around['newer']);
        $this->assertSame($old, (int)$around['older']['id']);
        $around = PuzzleManagement::neighbors(PuzzleManagement::findById($old), false);
        $this->assertSame($new, (int)$around['newer']['id']);
        $this->assertNull($around['older']);
    }

    public function testGroupByTopicSortsTopicsAndPutsUntaggedLast(): void
    {
        $groups = PuzzleManagement::groupByTopic([
            ['id' => 1, 'topics' => 'strategy,patterns'],
            ['id' => 2, 'topics' => ''],
            ['id' => 3, 'topics' => 'patterns'],
        ]);
        $this->assertSame(['patterns', 'strategy', ''], array_keys($groups));
        $this->assertSame([1, 3], array_column($groups['patterns'], 'id'));
        $this->assertSame([2], array_column($groups[''], 'id'));
    }

    public function testDeleteRemovesThePuzzleAndWritesAreActivityLogged(): void
    {
        $id = $this->create();
        PuzzleManagement::update($this->admin, $id, ['title' => 'B']);
        PuzzleManagement::setPublished($this->eve, $id, true);
        PuzzleManagement::delete($this->eve, $id);
        $this->assertNull(PuzzleManagement::findById($id));

        $types = array_column(ActivityLog::list([], 10), 'action_type');
        foreach (['puzzle.create', 'puzzle.update', 'puzzle.publish', 'puzzle.delete'] as $type) {
            $this->assertContains($type, $types);
        }
    }

    public function testOnlyAnAdminCanChangeWhatAPuzzleSaysButItsOwnerCanTakeItDown(): void
    {
        $id = $this->create(['answer' => '8', 'is_published' => true]);
        $this->assertTrue(PuzzleManagement::canRewrite($this->admin));
        $this->assertFalse(PuzzleManagement::canRewrite($this->eve));
        $this->assertFalse(PuzzleManagement::canRewrite(null));

        foreach ([['title' => 'Mine now'], ['difficulty' => 3], ['answer' => '1'], ['hint_markdown' => 'The answer is 8']] as $change) {
            try {
                PuzzleManagement::update($this->eve, $id, $change);
                $this->fail('the owner must not be able to change ' . key($change));
            } catch (RuntimeException $e) {
                $this->assertSame('Only an admin can change a puzzle.', $e->getMessage());
            }
        }
        $p = PuzzleManagement::findById($id);
        $this->assertSame(['The Ribbon Loop', 1, '8', ''], [$p['title'], (int)$p['difficulty'], $p['answer'], $p['hint_markdown']]);

        PuzzleManagement::setPublished($this->eve, $id, false);
        $this->assertSame(0, (int)PuzzleManagement::findById($id)['is_published']);
        PuzzleManagement::delete($this->eve, $id);
        $this->assertNull(PuzzleManagement::findById($id));
    }

    public function testCleanUpFindsAndDeletesOnlyPuzzlesThatAreNotAsClaudeWroteThem(): void
    {
        $dean = test_seed_user('dean@example.com', 'Dean');
        // What "Write me a puzzle" leaves behind: a puzzle with a request record pointing at it.
        $byClaude = function (UserContext $owner, string $title): int {
            $id = PuzzleManagement::create($owner, $owner->id, ['title' => $title, 'question_markdown' => 'q', 'answer' => '1', 'is_published' => true]);
            pdo()->prepare("INSERT INTO puzzle_generations (user_id, status, puzzle_id) VALUES (?, 'done', ?)")->execute([$owner->id, $id]);
            return $id;
        };
        $untouched = $byClaude($this->eve, 'Untouched');
        $edited = $byClaude($this->eve, 'Edited');
        PuzzleManagement::update($this->admin, $edited, ['hint_markdown' => 'The answer is 1']);
        $handMade = PuzzleManagement::create($dean, $dean->id, ['title' => 'By hand', 'question_markdown' => 'q', 'answer' => '1', 'is_published' => true]);
        $deansOwn = $byClaude($dean, 'Deans untouched');
        // Taking a puzzle down and putting it back is not an edit.
        PuzzleManagement::setPublished($this->eve, $untouched, false);
        PuzzleManagement::setPublished($this->eve, $untouched, true);

        // Answers and trophies that rest on the doomed puzzles.
        PuzzleAnswerManagement::submit($this->eve, $handMade, '1');
        PuzzleAnswerManagement::submit($this->eve, $deansOwn, '1');
        $this->assertSame(['posted_1', 'posted_2', 'solved_1', 'visited_1'], array_keys(TrophyManagement::wonBy($this->eve->id)));

        $found = array_column(PuzzleManagement::listNotAsWritten(), 'why', 'title');
        $this->assertEquals(['By hand' => 'written by hand', 'Edited' => 'edited by hand'], $found);

        try {
            PuzzleManagement::deleteNotAsWritten($this->eve);
            $this->fail('only an admin may clean up');
        } catch (RuntimeException $e) {
            $this->assertNotNull(PuzzleManagement::findById($handMade));
        }

        $this->assertSame(2, PuzzleManagement::deleteNotAsWritten($this->admin));
        $this->assertNull(PuzzleManagement::findById($handMade));
        $this->assertNull(PuzzleManagement::findById($edited));
        $this->assertNotNull(PuzzleManagement::findById($untouched));
        $this->assertNotNull(PuzzleManagement::findById($deansOwn));
        $this->assertSame([], PuzzleManagement::listNotAsWritten());
        $this->assertSame(0, PuzzleManagement::deleteNotAsWritten($this->admin), 'nothing left to do');
        $this->assertNotNull(UserManagement::findById($dean->id), 'accounts stay');

        // Trophies follow what is still true: Eve has one puzzle posted and one solve left, on Dean's site.
        $removed = TrophyManagement::recalculateAll($this->admin);
        $this->assertSame(['posted_1', 'solved_1', 'visited_1'], array_keys(TrophyManagement::wonBy($this->eve->id)));
        $this->assertSame(2, $removed, 'posted_2 no longer holds for Eve, nor for Dean, who keeps posted_1');
        $this->assertSame(['posted_1'], array_keys(TrophyManagement::wonBy($dean->id)));
        $this->assertSame(0, TrophyManagement::recalculateAll($this->admin));
    }
}
