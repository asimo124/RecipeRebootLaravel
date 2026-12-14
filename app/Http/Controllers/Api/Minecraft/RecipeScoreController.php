<?php

namespace App\Http\Controllers\Api\Minecraft;

use App\Http\Controllers\Controller;
use App\Http\Requests\Minecraft\ScoreRecipesRequest;
use App\Http\Resources\Minecraft\ScoredRecipeResource;
use App\Services\Minecraft\RecipeCatalog;
use App\Services\Minecraft\RecipeScorer;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class RecipeScoreController extends Controller
{
    public function __construct(
        private readonly RecipeCatalog $catalog,
        private readonly RecipeScorer $scorer,
    ) {}

    public function buildable(ScoreRecipesRequest $request): AnonymousResourceCollection
    {
        $catalog = $this->catalog->get();

        return $this->respond($request, $catalog['items'], $catalog['recipes']);
    }

    public function uses(ScoreRecipesRequest $request, string $item): AnonymousResourceCollection
    {
        $catalog = $this->catalog->get();
        abort_unless(isset($catalog['items'][$item]), 404, 'Item not found.');

        $recipes = array_filter($catalog['recipes'], function (array $recipe) use ($item) {
            foreach ($recipe['ingredients'] as $ingredient) {
                if (in_array($item, $ingredient['options'], true)) {
                    return true;
                }
            }

            return false;
        });

        return $this->respond($request, $catalog['items'], $recipes);
    }

    private function respond(ScoreRecipesRequest $request, array $items, array $recipes): AnonymousResourceCollection
    {
        $types = $request->validated('types') ?? [];
        $search = trim($request->validated('q') ?? '');
        $minPercent = (int) $request->validated('min_percent', 0);
        $page = (int) $request->validated('page', 1);
        $perPage = (int) $request->validated('per_page', 50);

        $inventory = $request->inventory();
        $unknown = array_keys(array_diff_key($inventory, $items));

        $recipes = array_filter($recipes, fn (array $recipe) => ($types === [] || in_array($recipe['type'], $types, true))
            && ($search === '' || mb_stripos($recipe['result']['name'], $search) !== false));

        $rows = $this->scorer->rank($recipes, array_intersect_key($inventory, $items));
        if ($minPercent > 0) {
            $rows = array_values(array_filter($rows, fn (array $row) => $row['percent'] >= $minPercent));
        }

        return ScoredRecipeResource::collection(array_slice($rows, ($page - 1) * $perPage, $perPage))
            ->additional(['meta' => [
                'total' => count($rows),
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil(count($rows) / $perPage)),
                'unknown_items' => array_map('strval', $unknown),
            ]]);
    }
}
