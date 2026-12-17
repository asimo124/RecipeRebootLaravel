<?php

namespace App\Models\Gmail;

use App\Models\RecipeModel;

class Address extends RecipeModel
{
    protected $table = 'gm_addresses';

    protected $fillable = ['email', 'display_name'];
}
