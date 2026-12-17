<?php

namespace App\Models\Gmail;

use App\Models\RecipeModel;

class Attachment extends RecipeModel
{
    protected $table = 'gm_attachments';

    protected $casts = ['is_inline' => 'boolean'];
}
