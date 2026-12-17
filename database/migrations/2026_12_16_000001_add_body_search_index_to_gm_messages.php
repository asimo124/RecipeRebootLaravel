<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        // import_mbox.py creates the gm_* tables, so they may not exist on every install.
        if (! Schema::connection('pgsql')->hasTable('gm_messages')) {
            return;
        }

        // Must stay identical to App\Models\Gmail\Message::BODY_TSVECTOR.
        DB::connection('pgsql')->statement(
            'CREATE INDEX IF NOT EXISTS gm_messages_body_fts_idx ON gm_messages USING GIN '
            ."(to_tsvector('english', left(coalesce(body_text, body_html, ''), 250000)))"
        );
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement('DROP INDEX IF EXISTS gm_messages_body_fts_idx');
    }
};
