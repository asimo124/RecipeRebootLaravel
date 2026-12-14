<?php

namespace App\Console\Commands;

use App\Services\Minecraft\RecipeDataReader;
use App\Services\Minecraft\RecipeImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;

class ImportMinecraftRecipes extends Command
{
    protected $signature = 'recipes:import
                            {path : Folder made by scripts/minecraft-recipe-data.sh}
                            {--mc-version= : Game version (default: config minecraft.version)}';

    protected $description = 'Import vanilla Minecraft items and recipes into the mc_* PostgreSQL tables';

    public function handle(RecipeImporter $importer): int
    {
        $version = $this->option('mc-version') ?: config('minecraft.version');

        try {
            $summary = $importer->import(new RecipeDataReader(rtrim($this->argument('path'), '/')), $version);
        } catch (RuntimeException|JsonException $e) {
            $this->error('Import failed, nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Minecraft {$version}: {$summary['items']} items, {$summary['tags']} tags, ".array_sum($summary['recipes']).' recipes');
        $this->table(['Imported type', 'Recipes'], $this->rows($summary['recipes']));

        $skipped = array_map('count', $summary['skipped']);
        if ($skipped !== []) {
            $this->table(['Skipped type', 'Recipes'], $this->rows($skipped));
            Log::info("recipes:import skipped unsupported recipes for Minecraft {$version}", $summary['skipped']);
        }

        return self::SUCCESS;
    }

    private function rows(array $counts): array
    {
        return array_map(null, array_keys($counts), array_values($counts));
    }
}
