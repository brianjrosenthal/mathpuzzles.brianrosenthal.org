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
        PuzzleManagement::update($this->eve, $id, ['title' => 'The Ribbon Knot', 'difficulty' => 3, 'slug' => 'the-ribbon-loop']);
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
        PuzzleManagement::update($this->eve, $id, ['title' => 'B']);
        PuzzleManagement::setPublished($this->eve, $id, true);
        PuzzleManagement::delete($this->eve, $id);
        $this->assertNull(PuzzleManagement::findById($id));

        $types = array_column(ActivityLog::list([], 10), 'action_type');
        foreach (['puzzle.create', 'puzzle.update', 'puzzle.publish', 'puzzle.delete'] as $type) {
            $this->assertContains($type, $types);
        }
    }
}
