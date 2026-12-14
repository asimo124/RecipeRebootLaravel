<?php

namespace App\Services\Minecraft;

/**
 * Scores recipes by how much of their ingredient count an inventory covers.
 *
 * @phpstan-import-type CatalogRecipe from RecipeCatalog
 */
class RecipeScorer
{
    public const MAX_CRAFTABLE_TIMES = 999;

    /**
     * Score every recipe and put the most buildable first.
     *
     * @param  iterable<CatalogRecipe>  $recipes
     * @param  array<string, int>  $inventory  item ID => quantity
     * @return list<array>
     */
    public function rank(iterable $recipes, array $inventory): array
    {
        $scored = [];
        foreach ($recipes as $recipe) {
            $scored[] = $this->score($recipe, $inventory);
        }

        usort($scored, fn (array $a, array $b) => [$b['percent'], $b['craftable_times'], $a['missing']] <=> [$a['percent'], $a['craftable_times'], $b['missing']]
            ?: strcasecmp($a['recipe']['result']['name'], $b['recipe']['result']['name'])
            ?: strcmp($a['recipe']['key'], $b['recipe']['key']));

        return $scored;
    }

    /**
     * @param  CatalogRecipe  $recipe
     * @param  array<string, int>  $inventory  item ID => quantity
     * @return array{recipe: array, percent: int, craftable_times: int, missing: int, ingredients: list<array>}
     */
    public function score(array $recipe, array $inventory): array
    {
        $pool = $inventory;
        $have = $this->allocate($recipe['ingredients'], $pool);

        $needed = 0;
        $taken = 0;
        $ingredients = [];
        foreach ($recipe['ingredients'] as $i => $ingredient) {
            $needed += $ingredient['needed'];
            $taken += min($have[$i], $ingredient['needed']);
            $ingredients[] = [
                'label' => $ingredient['label'],
                'needed' => $ingredient['needed'],
                'have' => $have[$i],
                'options' => $ingredient['options'],
            ];
        }

        return [
            'recipe' => [
                'key' => $recipe['key'],
                'type' => $recipe['type'],
                'category' => $recipe['category'],
                'result' => $recipe['result'],
            ],
            'percent' => intdiv(100 * $taken, $needed),
            'craftable_times' => $taken === $needed ? $this->craftableTimes($recipe, $have, $pool) : 0,
            'missing' => $needed - $taken,
            'ingredients' => $ingredients,
        ];
    }

    /**
     * Take one craft's worth of items out of the pool. Ingredients with the
     * fewest options choose first, so flexible ones can't starve them.
     *
     * @param  array<string, int>  $pool  reduced by what was taken
     * @return array<int, int> ingredient index => how many were available to it
     */
    private function allocate(array $ingredients, array &$pool): array
    {
        $order = array_keys($ingredients);
        if (count($order) > 1) {
            usort($order, fn (int $a, int $b) => count($ingredients[$a]['options']) <=> count($ingredients[$b]['options']));
        }

        $have = [];
        foreach ($order as $i) {
            $stock = [];
            foreach ($ingredients[$i]['options'] as $item) {
                if (($pool[$item] ?? 0) > 0) {
                    $stock[$item] = $pool[$item];
                }
            }
            $have[$i] = array_sum($stock);

            arsort($stock);
            $need = $ingredients[$i]['needed'];
            foreach ($stock as $item => $quantity) {
                $take = min($need, $quantity);
                $pool[$item] -= $take;
                $need -= $take;
                if ($need === 0) {
                    break;
                }
            }
        }

        return $have;
    }

    /**
     * @param  array<int, int>  $have  from the first, successful allocation
     * @param  array<string, int>  $pool  what that allocation left
     */
    private function craftableTimes(array $recipe, array $have, array $pool): int
    {
        // With no item shared between ingredients, repeating the allocation
        // always ends when the scarcest ingredient runs out, so just divide.
        if (! $recipe['shares_items']) {
            $times = self::MAX_CRAFTABLE_TIMES;
            foreach ($recipe['ingredients'] as $i => $ingredient) {
                $times = min($times, intdiv($have[$i], $ingredient['needed']));
            }

            return $times;
        }

        for ($times = 1; $times < self::MAX_CRAFTABLE_TIMES; $times++) {
            $have = $this->allocate($recipe['ingredients'], $pool);
            foreach ($recipe['ingredients'] as $i => $ingredient) {
                if ($have[$i] < $ingredient['needed']) {
                    return $times;
                }
            }
        }

        return $times;
    }
}
