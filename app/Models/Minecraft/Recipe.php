<?php

namespace App\Models\Minecraft;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recipe extends Model
{
    protected $connection = 'pgsql';

    protected $table = 'mc_recipes';

    public $timestamps = false;

    protected $fillable = ['mc_version', 'key', 'type', 'category', 'result_item_id', 'result_count'];

    protected $casts = ['result_count' => 'integer'];

    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeIngredient::class, 'recipe_id');
    }

    public function resultItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'result_item_id');
    }
}
