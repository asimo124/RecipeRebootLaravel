<?php

namespace Tests\Feature\Minecraft;

use App\Models\Minecraft\Item;
use App\Models\Minecraft\Recipe;
use App\Models\Minecraft\Tag;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Runs against the real pgsql database; every change is rolled back. */
class ImportMinecraftRecipesTest extends TestCase
{
    use DatabaseTransactions;

    private const VERSION = 'phpunit';

    protected array $connectionsToTransact = ['pgsql'];

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/mc-import-'.uniqid();
        $this->write('reports/registries.json', ['minecraft:item' => ['entries' => array_fill_keys([
            'minecraft:air', 'minecraft:oak_planks', 'minecraft:birch_planks', 'minecraft:stick', 'minecraft:coal',
            'minecraft:charcoal', 'minecraft:torch', 'minecraft:chest', 'minecraft:stone', 'minecraft:stone_slab',
            'minecraft:music_disc_13', 'minecraft:music_disc_cat',
        ], ['protocol_id' => 0])]]);
        $this->write('assets/minecraft/lang/en_us.json', ['block.minecraft.chest' => 'Chest', 'item.minecraft.stick' => 'Stick', 'item.minecraft.music_disc_13' => 'Music Disc', 'item.minecraft.music_disc_cat' => 'Music Disc']);
        $this->write('data/minecraft/tags/item/oak.json', ['values' => ['minecraft:oak_planks']]);
        $this->write('data/minecraft/tags/item/planks.json', ['values' => ['#minecraft:oak', ['id' => 'minecraft:birch_planks', 'required' => false]]]);
        $this->recipe('chest', ['type' => 'minecraft:crafting_shaped', 'category' => 'misc', 'pattern' => ['###', '# #', '###'], 'key' => ['#' => '#minecraft:planks'], 'result' => ['id' => 'minecraft:chest']]);
        $this->recipe('torch', ['type' => 'minecraft:crafting_shaped', 'pattern' => ['X', '#'], 'key' => ['#' => ['item' => 'minecraft:stick'], 'X' => ['minecraft:coal', 'minecraft:charcoal']], 'result' => ['id' => 'minecraft:torch', 'count' => 4]]);
        $this->recipe('stick', ['type' => 'minecraft:crafting_shapeless', 'ingredients' => [['tag' => 'minecraft:planks'], ['tag' => 'minecraft:planks']], 'result' => ['item' => 'minecraft:stick', 'count' => 4]]);
        $this->recipe('slab', ['type' => 'minecraft:stonecutting', 'ingredient' => 'minecraft:stone', 'result' => 'minecraft:stone_slab', 'count' => 2]);
        $this->recipe('potion', ['type' => 'minecraft:brewing']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);
        parent::tearDown();
    }

    public function test_it_imports_items_tags_and_recipes(): void
    {
        $this->assertSame(0, $this->import());

        $names = Item::where('mc_version', self::VERSION)->pluck('name', 'key');
        $this->assertCount(11, $names);
        $this->assertSame('Music Disc Cat', $names['minecraft:music_disc_cat']);
        $this->assertSame('Chest', $names['minecraft:chest']);
        $this->assertSame('Oak Planks', $names['minecraft:oak_planks']);

        $planks = Tag::where('mc_version', self::VERSION)->firstWhere('key', 'minecraft:planks');
        $this->assertSame('Any Planks', $planks->label);
        $this->assertCount(2, $planks->items);

        $this->assertSame([[8, 'minecraft:planks', ['minecraft:birch_planks', 'minecraft:oak_planks']]], $this->ingredients('chest'));
        $this->assertEqualsCanonicalizing([
            [1, null, ['minecraft:charcoal', 'minecraft:coal']],
            [1, null, ['minecraft:stick']],
        ], $this->ingredients('torch'));
        $this->assertSame(2, $this->ingredients('stick')[0][0]);
        $this->assertSame(2, $this->find('slab')->result_count);
        $this->assertNull($this->find('potion'));
    }

    public function test_importing_again_replaces_the_same_version(): void
    {
        $this->assertSame(0, $this->import());
        $chestId = Item::where('mc_version', self::VERSION)->firstWhere('key', 'minecraft:chest')->id;

        File::delete($this->path.'/data/minecraft/recipe/torch.json');
        $this->assertSame(0, $this->import());

        $this->assertSame(3, Recipe::where('mc_version', self::VERSION)->count());
        $this->assertSame($chestId, Item::where('mc_version', self::VERSION)->firstWhere('key', 'minecraft:chest')->id);
    }

    public function test_bad_data_leaves_the_existing_import_alone(): void
    {
        $this->assertSame(0, $this->import());
        $this->recipe('broken', ['type' => 'minecraft:smelting', 'ingredient' => 'minecraft:nope', 'result' => ['id' => 'minecraft:stone']]);

        $this->assertSame(1, $this->import());

        $this->assertSame(4, Recipe::where('mc_version', self::VERSION)->count());
    }

    private function import(): int
    {
        return Artisan::call('recipes:import', ['path' => $this->path, '--mc-version' => self::VERSION]);
    }

    private function find(string $name): ?Recipe
    {
        return Recipe::where('mc_version', self::VERSION)->firstWhere('key', "minecraft:{$name}");
    }

    private function ingredients(string $name): array
    {
        return $this->find($name)->ingredients()->with('tag', 'options')->get()
            ->map(fn ($i) => [$i->quantity, $i->tag?->key, $i->options->pluck('key')->sort()->values()->all()])
            ->all();
    }

    private function recipe(string $name, array $data): void
    {
        $this->write("data/minecraft/recipe/{$name}.json", $data);
    }

    private function write(string $file, array $data): void
    {
        File::ensureDirectoryExists(dirname("{$this->path}/{$file}"));
        File::put("{$this->path}/{$file}", json_encode($data));
    }
}
