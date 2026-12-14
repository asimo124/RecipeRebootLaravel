<?php

namespace App\Http\Resources\Minecraft;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Wraps one row from RecipeScorer. */
class ScoredRecipeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'recipe' => $this->resource['recipe'],
            'percent' => $this->resource['percent'],
            'craftable_times' => $this->resource['craftable_times'],
            'ingredients' => $this->resource['ingredients'],
        ];
    }
}
