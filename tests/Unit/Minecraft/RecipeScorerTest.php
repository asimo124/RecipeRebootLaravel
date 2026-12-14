<?php

namespace Tests\Unit\Minecraft;

use App\Services\Minecraft\RecipeScorer;
use PHPUnit\Framework\TestCase;

class RecipeScorerTest extends TestCase
{
    public function test_partial_recipes_round_down(): void
    {
        $chest = $this->recipe('Chest', [[8, ['oak_planks', 'birch_planks']]]);

        $this->assertSame([62, 0], $this->outcome($chest, ['oak_planks' => 5]));
        $this->assertSame([87, 0], $this->outcome($chest, ['oak_planks' => 4, 'birch_planks' => 3]));
    }

    public function test_surplus_of_one_ingredient_does_not_cover_another(): void
    {
        $torch = $this->recipe('Torch', [[1, ['coal', 'charcoal']], [1, ['stick']]]);

        $this->assertSame([50, 0], $this->outcome($torch, ['coal' => 3]));
    }

    public function test_craftable_times_mixes_options_and_reports_everything_on_hand(): void
    {
        $chest = $this->recipe('Chest', [[8, ['oak_planks', 'birch_planks']]]);
        $row = (new RecipeScorer)->score($chest, ['oak_planks' => 13, 'birch_planks' => 11]);

        $this->assertSame([100, 3, 24], [$row['percent'], $row['craftable_times'], $row['ingredients'][0]['have']]);
    }

    public function test_craftable_times_is_capped(): void
    {
        $this->assertSame([100, 999], $this->outcome($this->recipe('Planks', [[1, ['log']]]), ['log' => 100000]));
    }

    public function test_a_shared_item_is_not_counted_twice(): void
    {
        // The flexible ingredient is listed first, but the specific one must choose first.
        $recipe = $this->recipe('Shared', [[2, ['oak', 'birch']], [1, ['oak']]]);

        $this->assertSame([66, 0], $this->outcome($recipe, ['oak' => 2]));
        $this->assertSame([100, 1], $this->outcome($recipe, ['oak' => 1, 'birch' => 2]));
        $this->assertSame([100, 2], $this->outcome($recipe, ['oak' => 6]));
        $this->assertSame([100, 999], $this->outcome($recipe, ['oak' => 100000]));
    }

    public function test_empty_inventory_scores_zero(): void
    {
        $this->assertSame([0, 0], $this->outcome($this->recipe('Chest', [[8, ['oak_planks']]]), []));
    }

    public function test_rank_order(): void
    {
        $rows = (new RecipeScorer)->rank([
            $this->recipe('None', [[1, ['x']]]),
            $this->recipe('Half of four', [[4, ['b']]]),
            $this->recipe('Zebra', [[1, ['a']]]),
            $this->recipe('Half of two', [[1, ['a']], [1, ['x']]]),
            $this->recipe('Apple', [[1, ['a']]]),
            $this->recipe('Many', [[1, ['c']]]),
        ], ['a' => 1, 'b' => 2, 'c' => 9]);

        $this->assertSame(
            ['Many', 'Apple', 'Zebra', 'Half of two', 'Half of four', 'None'],
            array_map(fn ($row) => $row['recipe']['result']['name'], $rows)
        );
    }

    private function outcome(array $recipe, array $inventory): array
    {
        $row = (new RecipeScorer)->score($recipe, $inventory);

        return [$row['percent'], $row['craftable_times']];
    }

    private function recipe(string $name, array $ingredients): array
    {
        $options = array_merge(...array_column($ingredients, 1));

        return [
            'key' => $name,
            'type' => 'crafting_shaped',
            'category' => null,
            'result' => ['item' => $name, 'name' => $name, 'count' => 1],
            'shares_items' => count($options) !== count(array_unique($options)),
            'ingredients' => array_map(fn ($i) => ['label' => 'x', 'needed' => $i[0], 'options' => $i[1]], $ingredients),
        ];
    }
}
