<?php

namespace App\Http\Requests\Minecraft;

use App\Services\Minecraft\RecipeCatalog;
use App\Services\Minecraft\RecipeDataReader;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ScoreRecipesRequest extends FormRequest
{
    private const MAX_QUANTITY = 100000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Checked in one pass: per-entry rules are slow on large inventories.
            'inventory' => ['present', 'array', 'max:2000', function (string $attribute, mixed $value, Closure $fail) {
                foreach (is_array($value) ? $value : [] as $item => $quantity) {
                    if (! is_int($quantity) || $quantity < 0 || $quantity > self::MAX_QUANTITY) {
                        $fail("The quantity for {$item} must be a whole number from 0 to ".self::MAX_QUANTITY.'.');

                        return;
                    }
                }
            }],
            'types' => ['sometimes', 'array'],
            'types.*' => ['string', Rule::in(RecipeDataReader::SUPPORTED_TYPES)],
            'min_percent' => ['sometimes', 'integer', 'between:0,100'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }

    /** @return array<string, int> item ID without namespace => quantity */
    public function inventory(): array
    {
        $inventory = [];
        foreach ($this->validated('inventory') as $item => $quantity) {
            $id = RecipeCatalog::itemId((string) $item);
            $inventory[$id] = ($inventory[$id] ?? 0) + $quantity;
        }

        return $inventory;
    }
}
