<?php

namespace App\Models\Gmail;

use App\Models\RecipeModel;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One backed-up email. The gm_* tables are created and filled by import_mbox.py. */
class Message extends RecipeModel
{
    /**
     * Must stay identical to the expression in the gm_messages_body_fts_idx migration, or
     * PostgreSQL won't use the index. left() keeps huge emails under the 1 MB tsvector limit.
     */
    public const BODY_TSVECTOR = "to_tsvector('english', left(coalesce(body_text, body_html, ''), 250000))";

    protected $table = 'gm_messages';

    /** sent_at is a timestamptz, so the offset has to be written too. */
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $guarded = ['id'];

    protected $casts = [
        'sent_at' => 'datetime',
        'has_attachments' => 'boolean',
        'is_unread' => 'boolean',
        'headers' => 'array',
    ];

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class, 'gm_message_labels', 'message_id', 'label_id');
    }

    /** Everyone on the email; the pivot's kind is from, to, cc, bcc, reply_to or delivered_to. */
    public function addresses(): BelongsToMany
    {
        return $this->belongsToMany(Address::class, 'gm_message_recipients', 'message_id', 'address_id')
            ->withPivot('kind', 'name');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'message_id');
    }
}
