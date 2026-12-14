<?php

namespace App\Http\Resources\Minecraft;

use App\Services\Minecraft\RecipeCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Minecraft\Item */
class ItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'item' => RecipeCatalog::itemId($this->key),
            'name' => $this->name,
        ];
    }
}
