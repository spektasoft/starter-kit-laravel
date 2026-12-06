<?php

namespace Tests\Feature\Filament\Resources;

use App\Filament\Resources\Media\MediaResource;
use App\Filament\Resources\Media\Pages\CreateMedia;
use App\Filament\Resources\Media\Pages\ListMedia;
use App\Models\Media;
use App\Models\Permission;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use Tests\Support\FilamentResourceTestCase;

class MediaResourceTest extends FilamentResourceTestCase
{
    use RefreshDatabase;

    public function test_index_page_can_be_rendered(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get(MediaResource::getUrl('index'))->assertSuccessful();
    }

    public function test_table_columns_are_displayed_with_owned_media(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $media = Media::factory()->create(['creator_id' => $user->id]);

        $this->get(MediaResource::getUrl('index'))
            ->assertSee($media->pretty_name)
            ->assertSee($media->size_for_humans);
    }

    public function test_table_columns_are_not_displayed_with_unowned_media(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $media = Media::factory()->create();

        $this->get(MediaResource::getUrl('index'))
            ->assertDontSee($media->pretty_name)
            ->assertDontSee($media->size_for_humans);
    }

    public function test_table_columns_are_displayed_with_view_all_permission(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        // Assign 'view_all_media' permission to the user
        Permission::firstOrCreate(['name' => 'view_all_media']);
        $user->givePermissionTo('view_all_media');

        $media = Media::factory()->create();

        $this->get(MediaResource::getUrl('index'))
            ->assertSee($media->pretty_name)
            ->assertSee($media->size_for_humans);
    }

    public function test_creator_id_is_required_when_view_all_permission_is_granted(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Assign 'view_all_media' permission to the user
        Permission::firstOrCreate(['name' => 'view_all_media']);
        $user->givePermissionTo('view_all_media');

        // Assuming 'name' and 'file' are required fields for Media creation
        // and that 'creator_id' is the only field we are intentionally null for validation.
        $livewire = Livewire::test(CreateMedia::class);
        $livewire->fillForm([
            'name' => 'Test Media Name',
            'file' => UploadedFile::fake()->image('test_image.jpg'),
            'creator_id' => null,
        ]);
        $livewire->call('create');
        $livewire->assertHasErrors(['data.creator_id']);
    }

    public function test_can_filter_media_by_creator(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Permission::firstOrCreate(['name' => 'view_all_media']);
        $user->givePermissionTo('view_all_media');

        $media = Media::factory()->create(['creator_id' => $user->id]);
        $otherMedia = Media::factory()->create();

        Livewire::test(ListMedia::class)
            ->assertCanSeeTableRecords([$media, $otherMedia])
            ->filterTable('creator', $user->id)
            ->assertCanSeeTableRecords([$media])
            ->assertCanNotSeeTableRecords([$otherMedia]);
    }

    public function test_media_global_search_is_configured_correctly(): void
    {
        $user = User::factory()->create();
        Media::factory()->create([
            'name' => 'test-image.jpg',
            'title' => 'Stunning Landscape',
            'creator_id' => $user->id,
        ]);

        $this->actingAs($user);

        /** @var Collection<string|int, mixed> */
        $results = Filament::getGlobalSearchProvider()
            ?->getResults('Landscape')
            ?->getCategories()
            ->get(MediaResource::getPluralModelLabel(), collect());

        $this->assertCount(1, $results);
        /** @var GlobalSearchResult */
        $first = $results->first();
        $this->assertEquals('Stunning Landscape', $first->title);
    }
}
