<?php

namespace App\Services\Minecraft;

use App\Models\Minecraft\Item;
use App\Models\Minecraft\Recipe;
use App\Models\Minecraft\RecipeIngredient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Every item and recipe for one game version as plain arrays, cached so that
 * requests don't touch the recipe tables. Items are named by ID without the
 * "minecraft:" namespace.
 *
 * @phpstan-type Ingredient array{label: string, needed: int, options: list<string>}
 * @phpstan-type CatalogRecipe array{key: string, type: string, category: ?string, result: array{item: string, name: string, count: int}, shares_items: bool, ingredients: list<Ingredient>}
 */
class RecipeCatalog
{
    private const NAMESPACE = 'minecraft:';

    /** @return array{items: array<string, string>, recipes: list<CatalogRecipe>} */
    public function get(?string $version = null): array
    {
        $version ??= config('minecraft.version');

        return Cache::get($this->cacheKey($version)) ?? $this->refresh($version);
    }

    /** Rebuild the cached copy. The importer calls this after every import. */
    public function refresh(string $version): array
    {
        $catalog = $this->load($version);

        // Don't remember "nothing imported yet".
        if ($catalog['recipes'] !== []) {
            Cache::forever($this->cacheKey($version), $catalog);
        }

        return $catalog;
    }

    public static function itemId(string $key): string
    {
        return Str::after($key, self::NAMESPACE);
    }

    private function cacheKey(string $version): string
    {
        return "minecraft.catalog.v1.{$version}";
    }

    private function load(string $version): array
    {
        $items = [];
        foreach (Item::where('mc_version', $version)->orderBy('name')->get(['key', 'name']) as $item) {
            $items[self::itemId($item->key)] = $item->name;
        }

        $recipes = Recipe::where('mc_version', $version)
            ->with(['resultItem', 'ingredients' => fn ($query) => $query->orderBy('id'), 'ingredients.tag', 'ingredients.options'])
            ->orderBy('key')
            ->get()
            ->map(function (Recipe $recipe) {
                $ingredients = $recipe->ingredients->map(fn (RecipeIngredient $ingredient) => $this->ingredient($ingredient))->all();
                $options = array_merge(...array_column($ingredients, 'options'));

                return [
                    'key' => $recipe->key,
                    'type' => $recipe->type,
                    'category' => $recipe->category,
                    'result' => [
                        'item' => self::itemId($recipe->resultItem->key),
                        'name' => $recipe->resultItem->name,
                        'count' => $recipe->result_count,
                    ],
                    // True when one item could fill more than one ingredient.
                    'shares_items' => count($options) !== count(array_unique($options)),
                    'ingredients' => $ingredients,
                ];
            })
            ->all();

        return ['items' => $items, 'recipes' => $recipes];
    }

    /** @return Ingredient */
    private function ingredient(RecipeIngredient $ingredient): array
    {
        $options = $ingredient->options->sortBy('name')->values();

        return [
            'label' => match (true) {
                $options->count() === 1 => $options[0]->name,
                $ingredient->tag !== null => $ingredient->tag->label,
                $options->count() <= 3 => $options->pluck('name')->join(', ', ' or '),
                default => "{$options[0]->name} or ".($options->count() - 1).' others',
            },
            'needed' => $ingredient->quantity,
            'options' => $options->map(fn (Item $item) => self::itemId($item->key))->all(),
        ];
    }
}
