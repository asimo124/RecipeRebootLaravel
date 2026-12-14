<?php

namespace App\Models\Minecraft;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Tag extends Model
{
    protected $connection = 'pgsql';

    protected $table = 'mc_tags';

    public $timestamps = false;

    protected $fillable = ['mc_version', 'key', 'label'];

    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'mc_tag_items', 'tag_id', 'item_id');
    }
}
