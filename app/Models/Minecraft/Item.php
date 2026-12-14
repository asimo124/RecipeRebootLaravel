<?php

namespace App\Models\Minecraft;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    protected $connection = 'pgsql';

    protected $table = 'mc_items';

    public $timestamps = false;

    protected $fillable = ['mc_version', 'key', 'name'];

    /** Recipes that produce this item. */
    public function recipes(): HasMany
    {
        return $this->hasMany(Recipe::class, 'result_item_id');
    }

    /** Ingredient slots this item can fill. */
    public function usedInIngredients(): BelongsToMany
    {
        return $this->belongsToMany(RecipeIngredient::class, 'mc_ingredient_options', 'item_id', 'ingredient_id');
    }
}
