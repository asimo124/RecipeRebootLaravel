<?php

namespace App\Services\Minecraft;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RecipeImporter
{
    private const CHUNK = 1000;

    public function __construct(private readonly RecipeCatalog $catalog) {}

    /**
     * Replace all data for one game version, in a single transaction.
     *
     * @return array{items: int, tags: int, recipes: array<string, int>, skipped: array<string, list<string>>}
     */
    public function import(RecipeDataReader $reader, string $version): array
    {
        // Read everything first so bad input fails before the database is touched.
        $items = $reader->items();
        $tags = $reader->tags();
        ['recipes' => $recipes, 'skipped' => $skipped] = $reader->recipes();

        DB::connection('pgsql')->transaction(function (ConnectionInterface $db) use ($reader, $version, $items, $tags, $recipes) {
            $db->table('mc_recipes')->where('mc_version', $version)->delete();
            $db->table('mc_tags')->where('mc_version', $version)->delete();

            $itemIds = $this->saveItems($db, $version, $items);
            $tagIds = $this->saveTags($db, $version, $reader, $tags, $itemIds);
            $this->saveRecipes($db, $version, $recipes, $itemIds, $tagIds);
        });

        $this->catalog->refresh($version);

        $byType = array_fill_keys(RecipeDataReader::SUPPORTED_TYPES, 0);
        foreach ($recipes as $recipe) {
            $byType[$recipe['type']]++;
        }
        ksort($skipped);

        return ['items' => count($items), 'tags' => count($tags), 'recipes' => $byType, 'skipped' => $skipped];
    }

    /** @return array<string, int> item key => id */
    private function saveItems(ConnectionInterface $db, string $version, array $items): array
    {
        $rows = [];
        foreach ($items as $key => $name) {
            $rows[] = ['mc_version' => $version, 'key' => $key, 'name' => $name];
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $db->table('mc_items')->upsert($chunk, ['mc_version', 'key'], ['name']);
        }
        $db->table('mc_items')->where('mc_version', $version)->whereNotIn('key', array_keys($items))->delete();

        return $db->table('mc_items')->where('mc_version', $version)->pluck('id', 'key')->all();
    }

    /** @return array<string, int> tag key => id */
    private function saveTags(ConnectionInterface $db, string $version, RecipeDataReader $reader, array $tags, array $itemIds): array
    {
        $rows = [];
        foreach (array_keys($tags) as $key) {
            $rows[] = ['mc_version' => $version, 'key' => $key, 'label' => $reader->tagLabel($key)];
        }
        $this->insert($db, 'mc_tags', $rows);
        $tagIds = $db->table('mc_tags')->where('mc_version', $version)->pluck('id', 'key')->all();

        $rows = [];
        foreach ($tags as $key => $itemKeys) {
            foreach ($itemKeys as $itemKey) {
                $rows[] = ['tag_id' => $tagIds[$key], 'item_id' => $this->itemId($itemIds, $itemKey, "tag #{$key}")];
            }
        }
        $this->insert($db, 'mc_tag_items', $rows);

        return $tagIds;
    }

    private function saveRecipes(ConnectionInterface $db, string $version, array $recipes, array $itemIds, array $tagIds): void
    {
        $rows = [];
        foreach ($recipes as $key => $recipe) {
            $rows[] = [
                'mc_version' => $version,
                'key' => $key,
                'type' => $recipe['type'],
                'category' => $recipe['category'],
                'result_item_id' => $this->itemId($itemIds, $recipe['result'], $key),
                'result_count' => $recipe['count'],
            ];
        }
        $this->insert($db, 'mc_recipes', $rows);
        $recipeIds = $db->table('mc_recipes')->where('mc_version', $version)->pluck('id', 'key')->all();

        $options = [];
        foreach ($recipes as $key => $recipe) {
            foreach ($recipe['ingredients'] as $ingredient) {
                $ingredientId = $db->table('mc_recipe_ingredients')->insertGetId([
                    'recipe_id' => $recipeIds[$key],
                    'quantity' => $ingredient['quantity'],
                    'tag_id' => $ingredient['tag'] === null ? null : $tagIds[$ingredient['tag']],
                ]);
                foreach ($ingredient['options'] as $itemKey) {
                    $options[] = ['ingredient_id' => $ingredientId, 'item_id' => $this->itemId($itemIds, $itemKey, $key)];
                }
            }
        }
        $this->insert($db, 'mc_ingredient_options', $options);
    }

    private function insert(ConnectionInterface $db, string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $db->table($table)->insert($chunk);
        }
    }

    private function itemId(array $itemIds, string $key, string $usedBy): int
    {
        return $itemIds[$key] ?? throw new RuntimeException("Unknown item {$key} used by {$usedBy}.");
    }
}
