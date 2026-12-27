<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\ApiTokenResource\Pages;

use App\Filament\Admin\Resources\ApiTokenResource;
use App\Models\ApiToken;
use App\Models\User;
use App\Support\Auth\TokenAbilities;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Página de creación de tokens Sanctum administrativos desde el panel Filament.
 * Muestra el token en texto plano una única vez mediante notificación persistente.
 */
class CreateApiToken extends CreateRecord
{
    protected static string $resource = ApiTokenResource::class;

    /** @var string|null Token en texto plano disponible únicamente tras crearlo */
    protected ?string $plainTextToken = null;

    /**
     * Resetea el valor temporal del token antes de ejecutar la creación.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->plainTextToken = null;

        return $data;
    }

    /**
     * Crea el token utilizando Sanctum (`createToken`) con validación estricta de rol,
     * frontera Admin vs SuperAdmin (Admin solo puede emitir para sí mismo) y abilities.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();
        $targetUser = User::withTrashed()->findOrFail((int) $data['tokenable_id']);

        if (! $targetUser->is_active || $targetUser->trashed()) {
            throw ValidationException::withMessages([
                'data.tokenable_id' => __('filament.api_token_user_inactive'),
            ]);
        }

        if (! $targetUser->isAdmin()) {
            throw ValidationException::withMessages([
                'data.tokenable_id' => __('filament.api_token_user_must_be_admin'),
            ]);
        }

        if ($actor?->isSuperAdmin() !== true && (int) $targetUser->id !== (int) $actor?->id) {
            throw ValidationException::withMessages([
                'data.tokenable_id' => __('filament.api_token_own_only'),
            ]);
        }

        $requestedAbilities = array_values(array_unique(array_filter(
            array_map('strval', (array) ($data['abilities'] ?? [TokenAbilities::CONTENT_WRITE]))
        )));

        $allowed = array_keys(TokenAbilities::ADMIN_ABILITIES);
        $invalid = array_values(array_diff($requestedAbilities, $allowed));

        if ($requestedAbilities === [] || $invalid !== []) {
            throw ValidationException::withMessages([
                'data.abilities' => __('filament.api_token_invalid_abilities'),
            ]);
        }

        $expiresAt = ! empty($data['expires_at']) ? Carbon::parse((string) $data['expires_at']) : null;
        if ($expiresAt !== null && $expiresAt->lte(now())) {
            throw ValidationException::withMessages([
                'data.expires_at' => __('filament.api_token_expires_future'),
            ]);
        }

        $token = $targetUser->createToken((string) $data['name'], $requestedAbilities, $expiresAt);
        $this->plainTextToken = $token->plainTextToken;

        return ApiToken::query()->findOrFail($token->accessToken->id);
    }

    /**
     * Muestra el token recién emitido en una notificación persistente para copiarlo.
     */
    protected function getCreatedNotification(): ?Notification
    {
        if ($this->plainTextToken !== null) {
            return Notification::make()
                ->title(__('filament.api_token_created_copy_now'))
                ->body($this->plainTextToken)
                ->persistent()
                ->success();
        }

        return Notification::make()
            ->title(__('filament.api_token_created'))
            ->success();
    }

    /**
     * Redirige al listado de tokens tras la creación (no existe vista de edición).
     */
    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
