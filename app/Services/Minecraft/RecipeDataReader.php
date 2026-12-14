<?php

namespace App\Services\Minecraft;

use FilesystemIterator;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Reads the output of Minecraft's data generator into plain arrays.
 * Knows the file formats; knows nothing about the database.
 */
class RecipeDataReader
{
    public const SUPPORTED_TYPES = [
        'crafting_shaped',
        'crafting_shapeless',
        'smelting',
        'blasting',
        'smoking',
        'campfire_cooking',
        'stonecutting',
        'smithing_transform',
    ];

    /** @var array<string, list<string>> raw tag values by tag key */
    private array $rawTags = [];

    /** @var array<string, list<string>>|null */
    private ?array $tags = null;

    public function __construct(private readonly string $path)
    {
        if (! is_dir($path)) {
            throw new RuntimeException("Data folder not found: {$path}");
        }
    }

    /**
     * @return array<string, string> item key => display name
     */
    public function items(): array
    {
        $registry = $this->json($this->path.'/reports/registries.json');
        $entries = $registry['minecraft:item']['entries'] ?? [];
        if ($entries === []) {
            throw new RuntimeException('No items found in reports/registries.json.');
        }

        $langFile = $this->path.'/assets/minecraft/lang/en_us.json';
        $lang = is_file($langFile) ? $this->json($langFile) : [];

        $items = [];
        foreach (array_keys($entries) as $key) {
            if ($key === 'minecraft:air') {
                continue;
            }
            $id = str_replace([':', '/'], '.', $key);
            $items[$key] = $lang["item.{$id}"] ?? $lang["block.{$id}"] ?? $this->title($key);
        }

        // The game gives every music disc, smithing template and banner pattern
        // the same name, so name those from their IDs to tell them apart.
        $uses = array_count_values($items);
        foreach ($items as $key => $name) {
            if ($uses[$name] > 1) {
                $items[$key] = $this->title($key);
            }
        }

        return $items;
    }

    /**
     * @return array<string, list<string>> tag key => item keys, with nested tags flattened
     */
    public function tags(): array
    {
        if ($this->tags !== null) {
            return $this->tags;
        }

        $this->rawTags = [];
        foreach ($this->jsonFiles(['data/minecraft/tags/item', 'data/minecraft/tags/items']) as $name => $file) {
            $this->rawTags["minecraft:{$name}"] = array_map(
                fn ($value) => is_array($value) ? $value['id'] : $value,
                $this->json($file)['values'] ?? []
            );
        }

        $tags = [];
        foreach (array_keys($this->rawTags) as $key) {
            $tags[$key] = array_values(array_unique($this->resolveTag($key, [])));
        }

        return $this->tags = $tags;
    }

    public function tagLabel(string $key): string
    {
        return 'Any '.$this->title($key);
    }

    /**
     * @return array{recipes: array<string, array{type: string, category: ?string, result: string, count: int, ingredients: list<array{quantity: int, tag: ?string, options: list<string>}>}>, skipped: array<string, list<string>>}
     */
    public function recipes(): array
    {
        $recipes = [];
        $skipped = [];

        foreach ($this->jsonFiles(['data/minecraft/recipe', 'data/minecraft/recipes']) as $name => $file) {
            $key = "minecraft:{$name}";
            $data = $this->json($file);
            $type = Str::after($data['type'] ?? 'unknown', 'minecraft:');

            if (! in_array($type, self::SUPPORTED_TYPES, true)) {
                $skipped[$type][] = $key;

                continue;
            }

            $result = $data['result'] ?? null;
            $resultKey = is_string($result) ? $result : ($result['id'] ?? $result['item'] ?? null);
            if ($resultKey === null) {
                throw new RuntimeException("Recipe {$key} has no result item.");
            }

            $recipes[$key] = [
                'type' => $type,
                'category' => $data['category'] ?? null,
                'result' => $resultKey,
                // Older stonecutting recipes keep the count beside the result.
                'count' => (int) ((is_array($result) ? $result['count'] ?? null : null) ?? $data['count'] ?? 1),
                'ingredients' => $this->ingredients($key, $type, $data),
            ];
        }

        if ($recipes === []) {
            throw new RuntimeException('No supported recipes found in data/minecraft/recipe.');
        }

        return ['recipes' => $recipes, 'skipped' => $skipped];
    }

    /**
     * @return list<array{quantity: int, tag: ?string, options: list<string>}>
     */
    private function ingredients(string $key, string $type, array $data): array
    {
        $slots = match ($type) {
            'crafting_shaped' => $this->shapedSlots($key, $data),
            'crafting_shapeless' => $data['ingredients'],
            'smithing_transform' => array_values(array_filter(
                [$data['template'] ?? null, $data['base'] ?? null, $data['addition'] ?? null]
            )),
            default => [$data['ingredient']],
        };

        $grouped = [];
        foreach ($slots as $slot) {
            $ingredient = $this->ingredient($key, $slot);
            $options = $ingredient['options'];
            sort($options);
            $id = ($ingredient['tag'] ?? '').'|'.implode(',', $options);
            $grouped[$id] ??= ['quantity' => 0] + $ingredient;
            $grouped[$id]['quantity']++;
        }

        if ($grouped === []) {
            throw new RuntimeException("Recipe {$key} has no ingredients.");
        }

        return array_values($grouped);
    }

    private function shapedSlots(string $key, array $data): array
    {
        $slots = [];
        foreach (str_split(str_replace(' ', '', implode('', $data['pattern']))) as $symbol) {
            $slots[] = $data['key'][$symbol]
                ?? throw new RuntimeException("Recipe {$key} uses undefined pattern symbol '{$symbol}'.");
        }

        return $slots;
    }

    /**
     * Accepts "item", "#tag", {"item": ...}, {"tag": ...}, or a list of any of these.
     *
     * @return array{tag: ?string, options: list<string>}
     */
    private function ingredient(string $recipeKey, string|array $slot): array
    {
        $entries = is_array($slot) && array_is_list($slot) ? $slot : [$slot];

        $tag = null;
        $options = [];
        foreach ($entries as $entry) {
            if (is_array($entry)) {
                $entry = isset($entry['tag']) ? '#'.$entry['tag'] : ($entry['item'] ?? '');
            }
            if (str_starts_with($entry, '#')) {
                $tagKey = substr($entry, 1);
                $options = [...$options, ...($this->tags()[$tagKey]
                    ?? throw new RuntimeException("Recipe {$recipeKey} uses unknown tag #{$tagKey}."))];
                $tag = count($entries) === 1 ? $tagKey : null;
            } elseif ($entry !== '') {
                $options[] = $entry;
            }
        }

        if ($options === []) {
            throw new RuntimeException("Recipe {$recipeKey} has an ingredient that no item satisfies.");
        }

        return ['tag' => $tag, 'options' => array_values(array_unique($options))];
    }

    /**
     * @param  list<string>  $parents
     * @return list<string>
     */
    private function resolveTag(string $key, array $parents): array
    {
        if (in_array($key, $parents, true)) {
            throw new RuntimeException("Item tag #{$key} includes itself.");
        }
        if (! isset($this->rawTags[$key])) {
            throw new RuntimeException("Unknown item tag #{$key}.");
        }

        $items = [];
        foreach ($this->rawTags[$key] as $value) {
            if (str_starts_with($value, '#')) {
                array_push($items, ...$this->resolveTag(substr($value, 1), [...$parents, $key]));
            } else {
                $items[] = $value;
            }
        }

        return $items;
    }

    private function title(string $key): string
    {
        return Str::title(str_replace(['_', '/'], ' ', Str::after($key, ':')));
    }

    /**
     * @param  list<string>  $folders  candidates, newest layout first
     * @return array<string, string> name relative to the folder (no extension) => file path, sorted
     */
    private function jsonFiles(array $folders): array
    {
        foreach ($folders as $folder) {
            $root = $this->path.'/'.$folder;
            if (! is_dir($root)) {
                continue;
            }

            $files = [];
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->getExtension() === 'json') {
                    $name = substr($file->getPathname(), strlen($root) + 1, -strlen('.json'));
                    $files[str_replace('\\', '/', $name)] = $file->getPathname();
                }
            }
            ksort($files);

            return $files;
        }

        throw new RuntimeException("Missing folder: {$this->path}/{$folders[0]}");
    }

    private function json(string $file): array
    {
        if (! is_file($file)) {
            throw new RuntimeException("Missing file: {$file}");
        }

        return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }
}
