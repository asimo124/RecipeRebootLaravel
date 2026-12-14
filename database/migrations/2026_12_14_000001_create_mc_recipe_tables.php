<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        $schema = Schema::connection('pgsql');

        $schema->create('mc_items', function (Blueprint $table) {
            $table->id();
            $table->string('mc_version', 32);
            $table->string('key');
            $table->string('name');
            $table->unique(['mc_version', 'key']);
        });

        $schema->create('mc_tags', function (Blueprint $table) {
            $table->id();
            $table->string('mc_version', 32);
            $table->string('key');
            $table->string('label');
            $table->unique(['mc_version', 'key']);
        });

        $schema->create('mc_tag_items', function (Blueprint $table) {
            $table->foreignId('tag_id')->constrained('mc_tags')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('mc_items')->cascadeOnDelete();
            $table->primary(['tag_id', 'item_id']);
            $table->index('item_id');
        });

        $schema->create('mc_recipes', function (Blueprint $table) {
            $table->id();
            $table->string('mc_version', 32);
            $table->string('key');
            $table->string('type', 64);
            $table->string('category', 64)->nullable();
            $table->foreignId('result_item_id')->constrained('mc_items')->cascadeOnDelete();
            $table->unsignedInteger('result_count')->default(1);
            $table->unique(['mc_version', 'key']);
            $table->index('result_item_id');
        });

        $schema->create('mc_recipe_ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_id')->constrained('mc_recipes')->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->foreignId('tag_id')->nullable()->constrained('mc_tags')->nullOnDelete();
            $table->index('recipe_id');
            $table->index('tag_id');
        });

        $schema->create('mc_ingredient_options', function (Blueprint $table) {
            $table->foreignId('ingredient_id')->constrained('mc_recipe_ingredients')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('mc_items')->cascadeOnDelete();
            $table->primary(['ingredient_id', 'item_id']);
            $table->index('item_id');
        });

        $pgsql = DB::connection('pgsql');
        $pgsql->statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $pgsql->statement('CREATE INDEX mc_items_name_trgm_idx ON mc_items USING GIN (name gin_trgm_ops)');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql');

        foreach (['mc_ingredient_options', 'mc_recipe_ingredients', 'mc_recipes', 'mc_tag_items', 'mc_tags', 'mc_items'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
