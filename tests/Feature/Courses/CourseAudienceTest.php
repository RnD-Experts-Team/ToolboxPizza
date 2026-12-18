<?php

namespace Tests\Feature\Courses;

use App\Models\UserStoreRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * GET course-audience: the assign screen's pickers. Store matching is EXACT -
 * an 'all' or NULL grant never counts toward a store.
 */
class CourseAudienceTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);

        $downtown = $this->store->store_number;
        $uptown = $this->otherStore->store_number;

        $this->grantStore($this->makeUser(1, 'Amal'), $downtown, 'crew');
        $this->grantStore($this->makeUser(2, 'Basel'), $downtown, 'shift_manager');
        $both = $this->makeUser(3, 'Carla');
        $this->grantStore($both, $downtown, 'crew');
        $this->grantStore($both, $uptown, 'crew');
        // Not counted: an unscoped grant, a legacy NULL grant, an inactive grant.
        $this->grantStore($this->makeUser(4, 'Dana HQ'), 'all', 'crew');
        UserStoreRole::query()->create(['id' => 500001, 'user_id' => $this->makeUser(5, 'Eli')->id, 'store_id' => null, 'role_name' => 'crew', 'active' => true]);
        $this->grantStore($this->makeUser(6, 'Fadi'), $uptown, 'crew', active: false);
        // (A grant for a user not replicated here cannot exist: user_store_roles
        // has a foreign key to users.)
    }

    public function test_stores_count_only_exact_active_grants_of_known_people(): void
    {
        $stores = $this->getJson('/api/v1/course-audience', $this->headers())->assertOk()->json('data.stores');

        $this->assertSame([
            ['store_number' => '03795-00001', 'name' => 'Downtown', 'people' => 3],
            ['store_number' => '03795-00002', 'name' => 'Uptown', 'people' => 1],
        ], $stores);
    }

    public function test_roles_are_the_ones_held_at_real_stores_with_head_counts(): void
    {
        $roles = $this->getJson('/api/v1/course-audience', $this->headers())->json('data.roles');

        $this->assertSame([
            ['name' => 'crew', 'people' => 2],
            ['name' => 'shift_manager', 'people' => 1],
        ], $roles);
    }

    public function test_people_are_listed_only_when_searched_with_their_stores(): void
    {
        $this->getJson('/api/v1/course-audience', $this->headers())->assertJsonPath('data.people', []);

        $people = $this->getJson('/api/v1/course-audience?search=carla', $this->headers())->json('data.people');
        $this->assertSame([[
            'id' => 3, 'name' => 'Carla 3', 'email' => 'u3@example.com', 'stores' => ['03795-00001', '03795-00002'],
        ]], $people);

        // Email matches too; someone with only an 'all' grant shows no store.
        $this->getJson('/api/v1/course-audience?search=u4@', $this->headers())
            ->assertJsonPath('data.people.0.name', 'Dana HQ 4')
            ->assertJsonPath('data.people.0.stores', []);
    }

    public function test_a_search_needs_two_characters_and_wildcards_are_literal(): void
    {
        $this->getJson('/api/v1/course-audience?search=a', $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('search');
        $this->getJson('/api/v1/course-audience?search=%25%25', $this->headers())
            ->assertOk()->assertJsonPath('data.people', []);
    }

    public function test_a_search_returns_at_most_fifty_people(): void
    {
        foreach (range(100, 160) as $id) {
            $this->makeUser($id, 'Zed');
        }

        $this->assertCount(50, $this->getJson('/api/v1/course-audience?search=zed', $this->headers())->json('data.people'));
    }
}
