<?php

namespace App\Http\Controllers\Api\Minecraft;

use App\Http\Controllers\Controller;
use App\Http\Resources\Minecraft\ItemResource;
use App\Models\Minecraft\Item;
use App\Services\Minecraft\RecipeCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ItemController extends Controller
{
    public function meta(RecipeCatalog $catalog): JsonResponse
    {
        $data = $catalog->get();
        $types = array_count_values(array_column($data['recipes'], 'type'));
        ksort($types);

        return response()->json(['data' => [
            'mc_version' => config('minecraft.version'),
            'recipe_types' => $types,
            'item_count' => count($data['items']),
            'recipe_count' => count($data['recipes']),
        ]]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            // High enough to fetch every item at once, e.g. to name a saved inventory.
            'limit' => ['sometimes', 'integer', 'between:1,5000'],
        ]);

        $query = Item::where('mc_version', config('minecraft.version'));

        $search = trim($data['q'] ?? '');
        if ($search !== '') {
            $term = addcslashes($search, '%_\\');
            $query
                ->where(fn ($q) => $q
                    ->where('name', 'ilike', "%{$term}%")
                    ->orWhereRaw("split_part(key, ':', 2) ilike ?", ["%{$term}%"]))
                ->orderByRaw('name ilike ? desc', [$term])
                ->orderByRaw('name ilike ? desc', ["{$term}%"]);
        }

        return ItemResource::collection($query->orderBy('name')->limit((int) ($data['limit'] ?? 20))->get());
    }

    public function show(string $item, RecipeCatalog $catalog): JsonResponse
    {
        $data = $catalog->get();
        abort_unless(isset($data['items'][$item]), 404, 'Item not found.');

        $recipes = [];
        foreach ($data['recipes'] as $recipe) {
            if ($recipe['result']['item'] === $item) {
                unset($recipe['shares_items']);
                $recipes[] = $recipe;
            }
        }

        return response()->json(['data' => [
            'item' => $item,
            'name' => $data['items'][$item],
            'recipes' => $recipes,
        ]]);
    }
}
