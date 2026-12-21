<?php

namespace Tests\Feature\Calendar;

use App\Models\UserStoreRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * GET calendar/people names each manager's stores by CODE, 'all' for every
 * store - even though user_store_roles holds stores.id (NULL for every store).
 */
class CalendarPeopleTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    public function test_stores_are_listed_by_code_and_all(): void
    {
        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);

        $amal = $this->makeUser(1, 'Amal');
        $this->grantStore($amal, $this->otherStore->store_number, 'Store Manager');
        $this->grantStore($amal, $this->store->store_number, 'store_manager');
        $this->grantStore($this->makeUser(2, 'Basel'), 'all', 'Store Manager');
        UserStoreRole::query()->create(['id' => 77, 'user_id' => $this->makeUser(3, 'Carla')->id, 'store_id' => null, 'role_name' => 'Store Manager', 'active' => true]);
        $this->grantStore($this->makeUser(4, 'Dina'), $this->store->store_number, 'crew');

        $this->withToken('t')->getJson('/api/v1/calendar/people')
            ->assertOk()
            ->assertExactJson(['data' => [
                ['id' => 1, 'name' => 'Amal 1', 'stores' => ['03795-00001', '03795-00002']],
                ['id' => 2, 'name' => 'Basel 2', 'stores' => ['all']],
                ['id' => 3, 'name' => 'Carla 3', 'stores' => ['all']],
            ]]);
    }
}
