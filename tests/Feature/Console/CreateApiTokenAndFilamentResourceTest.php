<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\Role;
use App\Filament\Admin\Resources\ApiTokenResource;
use App\Filament\Admin\Resources\ApiTokenResource\Pages\CreateApiToken;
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

    public function test_filament_api_token_resource_enforces_superadmin_boundary_and_creates_tokens(): void
    {
        $superAdmin = User::factory()->create([
            'role' => Role::SuperAdmin,
            'is_active' => true,
        ]);
        $admin = User::factory()->create([
            'role' => Role::Admin,
            'is_active' => true,
        ]);

        $superToken = $superAdmin->createToken('super-secret', [TokenAbilities::CONTENT_WRITE])->accessToken;
        $adminToken = $admin->createToken('admin-normal', [TokenAbilities::CONTENT_WRITE])->accessToken;

        // SuperAdmin accede a index y create y ve ambos tokens
        $this->actingAs($superAdmin)
            ->get(ApiTokenResource::getUrl('index'))
            ->assertSuccessful()
            ->assertSee('super-secret')
            ->assertSee('admin-normal');

        $this->actingAs($superAdmin)
            ->get(ApiTokenResource::getUrl('create'))
            ->assertSuccessful();

        // Admin accede pero NO ve el token del SuperAdmin
        $this->actingAs($admin)
            ->get(ApiTokenResource::getUrl('index'))
            ->assertSuccessful()
            ->assertSee('admin-normal')
            ->assertDontSee('super-secret');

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

        // Policy impide a Admin revocar el token de SuperAdmin
        $superApiToken = ApiToken::query()->findOrFail($superToken->id);
        $this->assertFalse($admin->can('delete', $superApiToken));
        $this->assertTrue($superAdmin->can('delete', $superApiToken));
    }
}
