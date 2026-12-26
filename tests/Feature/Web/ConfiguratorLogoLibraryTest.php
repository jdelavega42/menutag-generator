<?php

declare(strict_types=1);

use App\Jobs\GenerateMenuTagJob;
use App\Livewire\Configurator;
use App\Models\LogoAsset;
use App\Models\MenuTag;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Library picker in the Configurator (spec §5.5): a registered user reuses a
 * logo already in the library instead of uploading it again. Ownership is
 * enforced server-side through the LogoAssetPolicy `use` ability.
 */
function libraryLogo(User $user, string $name): LogoAsset
{
    $asset = LogoAsset::factory()->svg()->for($user)->create(['original_name' => $name]);

    Storage::disk('assets')->put($asset->disk_path, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>');

    return $asset;
}

it('offers the picker only when the library has logos', function (): void {
    Storage::fake('assets');

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(Configurator::class)
        ->assertDontSee('Scegli dalla libreria');

    libraryLogo($user, 'insegna.svg');

    Livewire::actingAs($user)
        ->test(Configurator::class)
        ->assertSee('Scegli dalla libreria (1)')
        // Closed picker: names and previews are not rendered yet.
        ->assertDontSee('insegna.svg');
});

it('lists only the logos of the current user once opened', function (): void {
    Storage::fake('assets');

    $user = User::factory()->create();
    libraryLogo($user, 'mio-logo.svg');
    libraryLogo(User::factory()->create(), 'logo-altrui.svg');

    Livewire::actingAs($user)
        ->test(Configurator::class)
        ->call('toggleLogoLibrary')
        ->assertSet('logoLibraryOpen', true)
        ->assertSee('mio-logo.svg')
        ->assertDontSee('logo-altrui.svg');
});

it('selects a library logo, previews it and closes the picker', function (): void {
    Storage::fake('assets');

    $user = User::factory()->create();
    $asset = libraryLogo($user, 'mio-logo.svg');

    Livewire::actingAs($user)
        ->test(Configurator::class)
        ->call('toggleLogoLibrary')
        ->call('selectLibraryLogo', $asset->id)
        ->assertSet('logoAssetId', $asset->id)
        ->assertSet('logoLibraryOpen', false)
        ->assertSet('logoPreviewUrl', fn (?string $url): bool => str_starts_with((string) $url, 'data:image/svg+xml;base64,'))
        ->assertDispatched('menutag-updated');

    // Choosing from the library never duplicates the asset.
    expect(LogoAsset::query()->count())->toBe(1);
});

it('refuses a logo that belongs to another user', function (): void {
    Storage::fake('assets');

    $foreign = libraryLogo(User::factory()->create(), 'logo-altrui.svg');

    Livewire::actingAs(User::factory()->create())
        ->test(Configurator::class)
        ->call('selectLibraryLogo', $foreign->id)
        ->assertForbidden();
});

it('keeps the library closed to guests', function (): void {
    Storage::fake('assets');

    $asset = libraryLogo(User::factory()->create(), 'logo.svg');

    Livewire::test(Configurator::class)
        ->assertDontSee('Scegli dalla libreria')
        ->call('selectLibraryLogo', $asset->id)
        ->assertForbidden();

    Livewire::test(Configurator::class)
        ->call('toggleLogoLibrary')
        ->assertForbidden();
});

it('submits a Coaster with the logo chosen from the library', function (): void {
    Queue::fake();
    Storage::fake('assets');

    $user = User::factory()->create();
    $asset = libraryLogo($user, 'mio-logo.svg');

    Livewire::actingAs($user)
        ->test(Configurator::class)
        ->call('onPresetSelected', 'coaster')
        ->call('selectLibraryLogo', $asset->id)
        ->call('submit')
        ->assertHasNoErrors();

    $record = MenuTag::query()->latest('id')->first();

    expect($record)->not->toBeNull()
        ->user_id->toBe($user->id)
        ->logo_asset_id->toBe($asset->id);

    Queue::assertPushed(GenerateMenuTagJob::class);
});
