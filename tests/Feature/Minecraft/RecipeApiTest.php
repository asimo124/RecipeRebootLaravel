<?php

namespace Tests\Feature\Minecraft;

use App\Models\Minecraft\Item;
use App\Models\Minecraft\Recipe;
use App\Models\Minecraft\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Runs against the real pgsql database; every change is rolled back. */
class RecipeApiTest extends TestCase
{
    use DatabaseTransactions;

    private const VERSION = 'phpunit';

    protected array $connectionsToTransact = ['pgsql'];

    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['minecraft.version' => self::VERSION]);
        Sanctum::actingAs(User::factory()->make(['id' => 1]));

        foreach (['Oak Log', 'Oak Planks', 'Birch Planks', 'Chest', 'Coal', 'Charcoal', 'Stick', 'Torch'] as $name) {
            $id = strtolower(str_replace(' ', '_', $name));
            $this->items[$id] = Item::create(['mc_version' => self::VERSION, 'key' => "minecraft:{$id}", 'name' => $name])->id;
        }

        $planks = Tag::create(['mc_version' => self::VERSION, 'key' => 'minecraft:planks', 'label' => 'Any Planks']);
        $this->recipe('oak_planks', 'crafting_shapeless', 4, [[1, ['oak_log']]]);
        $this->recipe('chest', 'crafting_shaped', 1, [[8, ['oak_planks', 'birch_planks'], $planks->id]]);
        $this->recipe('torch', 'crafting_shaped', 4, [[1, ['coal', 'charcoal']], [1, ['stick']]]);
        $this->recipe('charcoal', 'smelting', 1, [[1, ['oak_log']]]);
    }

    public function test_every_endpoint_needs_a_login(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/minecraft/meta')->assertUnauthorized();
        $this->getJson('/api/minecraft/items')->assertUnauthorized();
        $this->getJson('/api/minecraft/items/torch')->assertUnauthorized();
        $this->postJson('/api/minecraft/items/oak_log/uses', ['inventory' => []])->assertUnauthorized();
        $this->buildable([])->assertUnauthorized();
    }

    public function test_meta(): void
    {
        $this->getJson('/api/minecraft/meta')->assertOk()->assertExactJson(['data' => [
            'mc_version' => self::VERSION,
            'recipe_types' => ['crafting_shaped' => 2, 'crafting_shapeless' => 1, 'smelting' => 1],
            'item_count' => 8,
            'recipe_count' => 4,
        ]]);
    }

    public function test_item_search_matches_name_or_id_with_best_matches_first(): void
    {
        $this->assertSame(['Coal', 'Charcoal'], $this->getJson('/api/minecraft/items?q=coal')->json('data.*.name'));
        $this->assertSame(['oak_planks'], $this->getJson('/api/minecraft/items?q=oak_p')->json('data.*.item'));
        $this->assertSame([], $this->getJson('/api/minecraft/items?q=%25')->json('data'));
        $this->assertSame([], $this->getJson('/api/minecraft/items?q=minecraft')->json('data'));
        $this->getJson('/api/minecraft/items?limit=3')->assertJsonCount(3, 'data');
    }

    public function test_item_detail(): void
    {
        $this->getJson('/api/minecraft/items/torch')->assertOk()
            ->assertJsonPath('data.name', 'Torch')
            ->assertJsonPath('data.recipes.0.result.count', 4)
            ->assertJsonPath('data.recipes.0.ingredients.0.label', 'Charcoal or Coal');
        $this->getJson('/api/minecraft/items/nope')->assertNotFound();
    }

    public function test_buildable_scores_and_sorts(): void
    {
        $response = $this->buildable(['oak_planks' => 5, 'minecraft:birch_planks' => 3, 'coal' => 3, 'modded_gem' => 1])->assertOk();

        $this->assertSame(['Chest' => 100, 'Torch' => 50, 'Charcoal' => 0, 'Oak Planks' => 0], $this->percents($response));
        $response->assertJsonPath('meta.unknown_items', ['modded_gem'])
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('data.0.ingredients.0', ['label' => 'Any Planks', 'needed' => 8, 'have' => 8, 'options' => ['birch_planks', 'oak_planks']]);
    }

    public function test_logs_do_not_count_as_planks(): void
    {
        $response = $this->buildable(['oak_log' => 3]);

        $this->assertSame(0, $this->percents($response)['Chest']);
        $response->assertJsonPath('data.1.recipe.result.item', 'oak_planks')->assertJsonPath('data.1.craftable_times', 3);
    }

    public function test_empty_inventory_scores_everything_zero(): void
    {
        $this->assertSame([0], array_values(array_unique($this->percents($this->buildable([])->assertOk()))));
    }

    public function test_filters_and_paging(): void
    {
        $inventory = ['coal' => 1, 'oak_log' => 1];

        $this->assertSame(['Charcoal'], array_keys($this->percents($this->buildable($inventory, ['types' => ['smelting']]))));
        $this->assertSame(['Charcoal', 'Oak Planks'], array_keys($this->percents($this->buildable($inventory, ['min_percent' => 100]))));
        $this->assertSame(['Torch'], array_keys($this->percents($this->buildable($inventory, ['q' => 'tor']))));

        $page = $this->buildable($inventory, ['page' => 2, 'per_page' => 3])->assertJsonPath('meta.last_page', 2);
        $this->assertSame(['Chest'], array_keys($this->percents($page)));
    }

    public function test_uses_lists_only_recipes_with_the_item(): void
    {
        $response = $this->postJson('/api/minecraft/items/oak_log/uses', ['inventory' => ['oak_log' => 1]])->assertOk();

        $this->assertSame(['Charcoal' => 100, 'Oak Planks' => 100], $this->percents($response));
        $this->postJson('/api/minecraft/items/nope/uses', ['inventory' => []])->assertNotFound();
    }

    public function test_invalid_input_is_rejected(): void
    {
        foreach ([-1, 100001, 1.5, '5', null] as $quantity) {
            $this->buildable(['coal' => $quantity])->assertJsonValidationErrorFor('inventory');
        }
        $this->buildable(array_fill(0, 2001, 1))->assertJsonValidationErrorFor('inventory');
        $this->buildable([], ['types' => ['brewing']])->assertJsonValidationErrorFor('types.0');
        $this->postJson('/api/minecraft/recipes/buildable')->assertJsonValidationErrorFor('inventory');
    }

    private function buildable(array $inventory, array $options = [])
    {
        return $this->postJson('/api/minecraft/recipes/buildable', ['inventory' => $inventory] + $options);
    }

    private function percents($response): array
    {
        return array_column(array_map(
            fn ($row) => [$row['recipe']['result']['name'], $row['percent']],
            $response->json('data')
        ), 1, 0);
    }

    private function recipe(string $result, string $type, int $count, array $ingredients): void
    {
        $recipe = Recipe::create([
            'mc_version' => self::VERSION, 'key' => "minecraft:{$result}", 'type' => $type,
            'result_item_id' => $this->items[$result], 'result_count' => $count,
        ]);
        foreach ($ingredients as $ingredient) {
            $recipe->ingredients()->create(['quantity' => $ingredient[0], 'tag_id' => $ingredient[2] ?? null])
                ->options()->attach(array_map(fn ($id) => $this->items[$id], $ingredient[1]));
        }
    }
}
