<?php

namespace ErnestDefoe\Curio\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/** The profile's "Progress" lists: a member's items in progress or completed, as the page asks for them. */
class ProgressListTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-curio');

        $users = [];
        $groups = [];
        foreach ([3 => 'player', 4 => 'visitor', 5 => 'one', 6 => 'twenty'] as $id => $name) {
            $users[] = ['id' => $id, 'username' => $name, 'email' => "$name@machine.local", 'is_email_confirmed' => 1];
            $groups[] = ['user_id' => $id, 'group_id' => 3];
        }

        $this->prepareDatabase([User::class => $users, 'group_user' => $groups]);
    }

    private function seed(): void
    {
        $db = $this->database();
        $now = Carbon::now();
        $types = $db->table('curio_types');
        $games = (int) (clone $types)->where('slug', 'games')->value('id');
        $books = (int) (clone $types)->where('slug', 'books')->value('id');
        $db->table('curio_types')->where('id', $games)->update(['progress' => true]);
        // A type that stopped tracking progress: its items' old values stay out of the lists.
        $db->table('curio_types')->where('id', $books)->update(['progress' => false]);

        $collection = fn (int $id, int $user, int $type, string $visibility) => ['id' => $id, 'user_id' => $user, 'type_id' => $type, 'name' => 'Shelf', 'slug' => 'shelf', 'visibility' => $visibility, 'created_at' => $now, 'updated_at' => $now];
        $db->table('curio_collections')->insert([
            $collection(1, 3, $games, 'public'),
            $collection(2, 3, $games, 'members'),
            $collection(3, 3, $games, 'private'),
            $collection(4, 3, $books, 'public'),
            $collection(5, 5, $games, 'public'),
            $collection(6, 6, $games, 'public'),
        ]);

        $item = fn (int $collection, int $user, string $title, ?string $progress, ?int $daysAgo, string $status = 'owned') => [
            'collection_id' => $collection, 'user_id' => $user, 'title' => $title, 'status' => $status, 'progress' => $progress,
            'facet' => 'PS5', 'progress_changed_at' => $daysAgo === null ? null : $now->copy()->subDays($daysAgo), 'created_at' => $now, 'updated_at' => $now,
        ];
        $rows = [
            $item(1, 3, 'Older', 'in_progress', 3),
            $item(1, 3, 'Newest', 'in_progress', 1),
            $item(1, 3, 'Imported', 'in_progress', null),
            $item(1, 3, 'For trade', 'in_progress', 2, 'trade'),
            $item(1, 3, 'Wanted', 'in_progress', 0, 'wishlist'),
            $item(1, 3, 'Finished', 'completed', 4),
            $item(1, 3, 'Untouched', null, null),
            $item(2, 3, 'Members only', 'in_progress', 5),
            $item(3, 3, 'Private', 'in_progress', 0),
            $item(4, 3, 'Book', 'in_progress', 0),
            $item(5, 5, 'Alone', 'in_progress', 1),
        ];
        foreach (range(1, 20) as $n) {
            $rows[] = $item(6, 6, "Game $n", 'in_progress', $n);
        }
        $db->table('curio_items')->insert($rows);
    }

    /** @return list<string> the titles, in order, of one of the profile's lists */
    private function titles(int $user, string $progress, ?int $as = null, ?int &$queries = null): array
    {
        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        $response = $this->send($this->request('GET', '/api/curio-items', $as ? ['authenticatedAs' => $as] : [])->withQueryParams([
            'filter' => ['user' => $user, 'status' => 'owned', 'progress' => $progress],
            'include' => 'collection.type',
            'sort' => '-progressChangedAt,-createdAt',
            'page' => ['limit' => 24],
        ]));
        $queries = count($db->getQueryLog());
        $db->disableQueryLog();
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return array_map(fn ($item) => $item['attributes']['title'], json_decode((string) $response->getBody(), true)['data']);
    }

    #[Test]
    public function lists_what_the_reader_may_see_latest_first()
    {
        $this->app();
        $this->seed();

        // Latest change first, one never dated (imported) last; no wishlist, no type that stopped tracking progress.
        $this->assertSame(['Newest', 'For trade', 'Older', 'Imported'], $this->titles(3, 'in_progress'), 'a guest');
        $this->assertSame(['Newest', 'For trade', 'Older', 'Members only', 'Imported'], $this->titles(3, 'in_progress', 4), 'another member');
        $this->assertSame(['Finished'], $this->titles(3, 'completed', 4));

        $this->assertContains('Private', $this->titles(3, 'in_progress', 3), 'the owner sees their own private collection');
        foreach ([null, 4] as $reader) {
            $this->assertNotContains('Private', $this->titles(3, 'in_progress', $reader));
        }
    }

    #[Test]
    public function nothing_without_permission_to_see_collections()
    {
        $this->app();
        $this->seed();
        $this->database()->table('group_permission')->where('permission', 'ernestdefoe-curio.view')->delete();

        $this->assertSame([], $this->titles(3, 'in_progress'));
        $this->assertSame([], $this->titles(3, 'in_progress', 4));
    }

    #[Test]
    public function the_same_queries_for_1_item_as_for_20()
    {
        $this->app();
        $this->seed();
        foreach ([null, 1] as $reader) {
            // Warms what every request loads once (and a signed-in reader's last_seen_at update).
            $this->titles(5, 'in_progress', $reader);
            $this->assertCount(1, $this->titles(5, 'in_progress', $reader, $one));
            $this->assertCount(20, $this->titles(6, 'in_progress', $reader, $twenty));
            $this->assertSame($one, $twenty, $reader ? 'as an admin' : 'as a guest');
        }
    }
}
