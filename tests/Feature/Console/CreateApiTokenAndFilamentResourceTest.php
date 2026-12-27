<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\Role;
use App\Filament\Admin\Resources\ApiTokenResource;
use App\Filament\Admin\Resources\ApiTokenResource\Pages\CreateApiToken;
use App\Filament\Panel\Pages\ApiTokens as PanelApiTokens;
use App\Models\ApiToken;
use App\Models\User;
use App\Support\Auth\TokenAbilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CreateApiTokenAndFilamentResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_cli_creates_content_write_token_for_active_admin_and_rejects_invalid_cases(): void
    {
        $admin = User::factory()->create([
            'email' => 'editor@desdechipiona.es',
            'role' => Role::Admin,
            'is_active' => true,
        ]);
        $standardUser = User::factory()->create([
            'email' => 'vecino@desdechipiona.es',
            'role' => Role::User,
            'is_active' => true,
        ]);
        $inactiveAdmin = User::factory()->create([
            'email' => 'inactivo@desdechipiona.es',
            'role' => Role::Admin,
            'is_active' => false,
        ]);

        $this->artisan('api:token:create', [
            'email' => $admin->email,
            'name' => 'agente-editorial',
            '--abilities' => TokenAbilities::CONTENT_WRITE,
            '--expires-days' => '30',
        ])->assertSuccessful();

        $token = $admin->tokens()->where('name', 'agente-editorial')->first();
        $this->assertNotNull($token);
        $this->assertSame([TokenAbilities::CONTENT_WRITE], $token->abilities);
        $this->assertNotNull($token->expires_at);

        // Acepta el límite máximo de 3650 días y rechaza > 3650 o <= 0
        $this->artisan('api:token:create', [
            'email' => $admin->email,
            'name' => 'max-days',
            '--expires-days' => '3650',
        ])->assertSuccessful();

        $this->artisan('api:token:create', [
            'email' => $admin->email,
            'name' => 'too-many-days',
            '--expires-days' => '3651',
        ])->assertFailed();

        $this->artisan('api:token:create', [
            'email' => $admin->email,
            'name' => 'zero-days',
            '--expires-days' => '0',
        ])->assertFailed();

        // Rechaza wildcard '*'
        $this->artisan('api:token:create', [
            'email' => $admin->email,
            'name' => 'bad-wildcard',
            '--abilities' => '*',
        ])->assertFailed();

        // Rechaza usuario sin rol admin
        $this->artisan('api:token:create', [
            'email' => $standardUser->email,
            'name' => 'bad-role',
        ])->assertFailed();

        // Rechaza admin inactivo
        $this->artisan('api:token:create', [
            'email' => $inactiveAdmin->email,
            'name' => 'bad-inactive',
        ])->assertFailed();
    }

    public function test_filament_api_token_resource_enforces_own_only_for_admin_and_superadmin_management(): void
    {
        $superAdmin = User::factory()->create([
            'role' => Role::SuperAdmin,
            'is_active' => true,
        ]);
        $admin = User::factory()->create([
            'role' => Role::Admin,
            'is_active' => true,
        ]);
        $otherAdmin = User::factory()->create([
            'role' => Role::Admin,
            'is_active' => true,
        ]);

        $superToken = $superAdmin->createToken('super-secret', [TokenAbilities::CONTENT_WRITE])->accessToken;
        $adminToken = $admin->createToken('admin-normal', [TokenAbilities::CONTENT_WRITE])->accessToken;
        $otherAdminToken = $otherAdmin->createToken('other-admin-tok', [TokenAbilities::CONTENT_WRITE])->accessToken;

        // SuperAdmin accede a index y create y ve todos los tokens
        $this->actingAs($superAdmin)
            ->get(ApiTokenResource::getUrl('index'))
            ->assertSuccessful()
            ->assertSee('super-secret')
            ->assertSee('admin-normal')
            ->assertSee('other-admin-tok');

        $this->actingAs($superAdmin)
            ->get(ApiTokenResource::getUrl('create'))
            ->assertSuccessful();

        // Admin accede pero ÚNICAMENTE ve sus propios tokens (ni SuperAdmin ni otro Admin)
        $this->actingAs($admin)
            ->get(ApiTokenResource::getUrl('index'))
            ->assertSuccessful()
            ->assertSee('admin-normal')
            ->assertDontSee('super-secret')
            ->assertDontSee('other-admin-tok');

        // Admin crea un token de ingesta para sí mismo vía Livewire
        $this->actingAs($admin);
        Livewire::test(CreateApiToken::class)
            ->fillForm([
                'tokenable_id' => $admin->id,
                'name' => 'bot-chipiona-filament',
                'abilities' => [TokenAbilities::CONTENT_WRITE],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = ApiToken::query()->where('name', 'bot-chipiona-filament')->first();
        $this->assertNotNull($created);
        $this->assertSame($admin->id, (int) $created->tokenable_id);
        $this->assertSame([TokenAbilities::CONTENT_WRITE], $created->abilities);

        // Admin NO puede emitir un token para otro Admin ni con fecha de expiración en el pasado
        Livewire::test(CreateApiToken::class)
            ->fillForm([
                'tokenable_id' => $otherAdmin->id,
                'name' => 'forbidden-other-admin',
                'abilities' => [TokenAbilities::CONTENT_WRITE],
            ])
            ->call('create')
            ->assertHasFormErrors(['tokenable_id']);

        Livewire::test(CreateApiToken::class)
            ->fillForm([
                'tokenable_id' => $admin->id,
                'name' => 'past-expiry',
                'abilities' => [TokenAbilities::CONTENT_WRITE],
                'expires_at' => now()->subHour()->format('Y-m-d H:i:s'),
            ])
            ->call('create')
            ->assertHasFormErrors(['expires_at']);

        // Policies: update() siempre false; Admin solo puede borrar el suyo; SuperAdmin puede borrar cualquiera
        $superApiToken = ApiToken::query()->findOrFail($superToken->id);
        $adminApiToken = ApiToken::query()->findOrFail($adminToken->id);
        $otherApiToken = ApiToken::query()->findOrFail($otherAdminToken->id);

        $this->assertFalse($superAdmin->can('update', $superApiToken));
        $this->assertFalse($admin->can('update', $adminApiToken));
        $this->assertTrue($admin->can('delete', $adminApiToken));
        $this->assertFalse($admin->can('delete', $otherApiToken));
        $this->assertFalse($admin->can('delete', $superApiToken));
        $this->assertTrue($superAdmin->can('delete', $superApiToken));
        $this->assertTrue($superAdmin->can('delete', $otherApiToken));

        // Soft-deleted owner: user_name y belongsToSuperAdmin siguen funcionando con relación precargada null
        $this->actingAs($superAdmin);
        $trashedSuper = User::factory()->create([
            'name' => 'Antiguo SuperAdmin',
            'role' => Role::SuperAdmin,
            'is_active' => true,
        ]);
        $trashedToken = $trashedSuper->createToken('trashed-super-tok', [TokenAbilities::CONTENT_WRITE])->accessToken;
        $trashedSuper->delete();

        // Restaurar el token manualmente para simular un token huérfano con propietario en papelera
        $orphanToken = ApiToken::query()->find($trashedToken->id);
        if ($orphanToken === null) {
            $orphanToken = ApiToken::forceCreate([
                'tokenable_type' => User::class,
                'tokenable_id' => $trashedSuper->id,
                'name' => 'orphan-super-tok',
                'token' => hash('sha256', 'orphan-test-token'),
                'abilities' => [TokenAbilities::CONTENT_WRITE],
            ]);
        }

        $loadedOrphan = ApiToken::query()->with('tokenable')->findOrFail($orphanToken->id);
        $this->assertNull($loadedOrphan->getRelation('tokenable'));
        $this->assertSame('Antiguo SuperAdmin', $loadedOrphan->user_name);
        $this->assertFalse($admin->can('delete', $loadedOrphan));
    }

    public function test_user_panel_api_tokens_page_issues_session_ability_instead_of_wildcard(): void
    {
        $user = User::factory()->create([
            'role' => Role::Admin,
            'is_active' => true,
        ]);

        $this->actingAs($user);

        $page = new PanelApiTokens;
        $page->tokenName = 'mi-panel-token';
        $page->createToken();

        $token = $user->tokens()->where('name', 'mi-panel-token')->first();
        $this->assertNotNull($token);
        $this->assertSame(TokenAbilities::forSession(), $token->abilities);
        $this->assertNotContains('*', $token->abilities);
    }
}
