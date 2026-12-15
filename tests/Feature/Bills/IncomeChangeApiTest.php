<?php

namespace Tests\Feature\Bills;

use App\Models\Bills\CuIncomeChange;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Runs against the real bills database; every change is rolled back. */
class IncomeChangeApiTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['asimo124_bills'];

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->make(['id' => 1]));
    }

    public function test_every_endpoint_needs_a_login(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/income_changes/list.php')->assertUnauthorized();
        foreach (['create', 'update', 'delete'] as $action) {
            $this->postJson("/api/income_changes/{$action}.php")->assertUnauthorized();
        }
    }

    public function test_create_list_update_and_delete(): void
    {
        $id = $this->postJson('/api/income_changes/create.php', [
            'paycheck_date' => '2099-03-01',
            'income_change' => 200.5,
        ])->assertOk()->json('item.id');

        $this->getJson('/api/income_changes/list.php')->assertOk()
            ->assertJsonFragment(['id' => $id, 'paycheck_date' => '2099-03-01', 'income_change' => 200.5]);

        $this->postJson('/api/income_changes/update.php', [
            'id' => $id,
            'paycheck_date' => '2099-03-15',
            'income_change' => -300,
        ])->assertOk();

        $row = CuIncomeChange::query()->findOrFail($id);
        $this->assertSame('2099-03-15', $row->paycheck_date->format('Y-m-d'));
        $this->assertSame(-300.0, $row->income_change);

        $this->postJson('/api/income_changes/delete.php', ['id' => $id])->assertOk();
        $this->assertNull(CuIncomeChange::query()->find($id));
        $this->postJson('/api/income_changes/delete.php', ['id' => $id])->assertNotFound();
    }

    public function test_bad_input_is_rejected(): void
    {
        $before = CuIncomeChange::query()->count();

        foreach ([
            ['paycheck_date' => '2099-03-10', 'income_change' => 200],
            ['paycheck_date' => '2099-13-01', 'income_change' => 200],
            ['paycheck_date' => '', 'income_change' => 200],
            ['paycheck_date' => '2099-03-01', 'income_change' => 'abc'],
            ['paycheck_date' => '2099-03-01', 'income_change' => 0],
            ['paycheck_date' => '2099-03-01'],
        ] as $payload) {
            $this->postJson('/api/income_changes/create.php', $payload)->assertStatus(400);
        }

        $this->getJson('/api/income_changes/create.php')->assertStatus(405);
        $this->assertSame($before, CuIncomeChange::query()->count());
    }
}
