<?php

namespace App\Models\Gmail;

use App\Models\RecipeModel;

class Label extends RecipeModel
{
    protected $table = 'gm_labels';

    protected $fillable = ['name'];
}
