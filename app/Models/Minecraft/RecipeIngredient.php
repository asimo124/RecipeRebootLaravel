<?php

namespace App\Models\Minecraft;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class RecipeIngredient extends Model
{
    protected $connection = 'pgsql';

    protected $table = 'mc_recipe_ingredients';

    public $timestamps = false;

    protected $fillable = ['recipe_id', 'quantity', 'tag_id'];

    protected $casts = ['quantity' => 'integer'];

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class, 'recipe_id');
    }

    /** The tag this ingredient was written as, kept only for display. */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class, 'tag_id');
    }

    /** Every item that satisfies this ingredient. */
    public function options(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'mc_ingredient_options', 'ingredient_id', 'item_id');
    }
}
