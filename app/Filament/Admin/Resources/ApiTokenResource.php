<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Enums\Role;
use App\Filament\Admin\Resources\ApiTokenResource\Pages\CreateApiToken;
use App\Filament\Admin\Resources\ApiTokenResource\Pages\ListApiTokens;
use App\Models\ApiToken;
use App\Models\User;
use App\Support\Auth\TokenAbilities;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Recurso Filament para emitir y revocar tokens de API Sanctum (ingesta `content:write`)
 * desde el panel de administración (`/admin/api-tokens`).
 *
 * Un `Admin` únicamente puede ver, emitir y revocar sus propios tokens; la gestión de tokens
 * de terceros queda reservada exclusivamente a `SuperAdmin`.
 */
class ApiTokenResource extends Resource
{
    protected static ?string $model = ApiToken::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * Etiqueta singular del modelo.
     */
    public static function getModelLabel(): string
    {
        return __('filament.api_token');
    }

    /**
     * Etiqueta plural del modelo.
     */
    public static function getPluralModelLabel(): string
    {
        return __('filament.api_tokens');
    }

    /**
     * Grupo de navegación en el panel admin.
     */
    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_system');
    }

    /**
     * Formulario de emisión de tokens administrativos de ingesta.
     */
    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make(__('filament.api_token_new_section'))
                ->columns(1)
                ->visibleOn('create')
                ->schema([
                    Select::make('tokenable_id')
                        ->label(__('filament.user'))
                        ->options(fn () => static::manageableAdminUsers()->pluck('name', 'id'))
                        ->in(fn () => static::manageableAdminUsers()->pluck('id')->all())
                        ->default(fn () => auth()->id())
                        ->searchable()
                        ->required()
                        ->helperText(__('filament.api_token_user_help'))
                        ->columnSpanFull(),
                    Hidden::make('tokenable_type')->default(User::class),
                    TextInput::make('name')
                        ->label(__('filament.token_name'))
                        ->required()
                        ->maxLength(255)
                        ->helperText(__('filament.api_token_name_help'))
                        ->columnSpanFull(),
                    CheckboxList::make('abilities')
                        ->label(__('filament.api_token_abilities'))
                        ->options(TokenAbilities::ADMIN_ABILITIES)
                        ->descriptions(TokenAbilities::ADMIN_ABILITY_HINTS)
                        ->default([TokenAbilities::CONTENT_WRITE])
                        ->required()
                        ->helperText(__('filament.api_token_abilities_help'))
                        ->columnSpanFull(),
                    DateTimePicker::make('expires_at')
                        ->label(__('filament.expires_at'))
                        ->seconds(false)
                        ->after('now')
                        ->helperText(__('filament.api_token_expires_help'))
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
        ]);
    }

    /**
     * Tabla de consulta y revocación de tokens emitidos.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('user_name')
                    ->label(__('filament.user'))
                    ->placeholder('—'),
                TextColumn::make('name')
                    ->label(__('filament.token_name'))
                    ->searchable()
                    ->limit(40)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('abilities')
                    ->label(__('filament.api_token_abilities'))
                    ->formatStateUsing(fn ($state): string => is_array($state) ? implode(', ', $state) : (string) $state)
                    ->badge()
                    ->color(fn ($state): string => (
                        $state === TokenAbilities::CONTENT_WRITE
                        || (is_array($state) && in_array(TokenAbilities::CONTENT_WRITE, $state, true))
                    ) ? 'success' : 'gray')
                    ->toggleable(),
                TextColumn::make('last_used_at')
                    ->label(__('filament.last_used_at'))
                    ->dateTime('d/m/Y H:i')
                    ->placeholder(__('filament.never'))
                    ->sortable(),
                TextColumn::make('expires_at')
                    ->label(__('filament.expires_at'))
                    ->dateTime('d/m/Y H:i')
                    ->placeholder(__('filament.never_expires'))
                    ->color(fn ($state): string => $state && now()->gt($state) ? 'danger' : 'gray')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('filament.created_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('tokenable_id')
                    ->label(__('filament.user'))
                    ->visible(fn (): bool => auth()->user()?->isSuperAdmin() === true)
                    ->options(fn () => static::manageableUsers()->pluck('name', 'id')),
                Filter::make('expired')
                    ->label(__('filament.api_token_filter_expired'))
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('expires_at')->where('expires_at', '<', now())),
                Filter::make('unused')
                    ->label(__('filament.api_token_filter_unused'))
                    ->query(fn (Builder $query): Builder => $query->whereNull('last_used_at')),
            ])
            ->actions([
                DeleteAction::make()->label(__('filament.revoke')),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label(__('filament.revoke_selected'))
                        ->authorizeIndividualRecords('delete'),
                    BulkAction::make('revoke_user')
                        ->label(__('filament.revoke_all_user_tokens'))
                        ->icon('heroicon-o-shield-exclamation')
                        ->color('danger')
                        ->visible(fn (): bool => auth()->user()?->isSuperAdmin() === true)
                        ->requiresConfirmation()
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records): void {
                            if (auth()->user()?->isSuperAdmin() !== true) {
                                return;
                            }

                            $reachableUserIds = static::manageableUsers()->pluck('id');
                            $users = $records
                                ->filter(static fn (ApiToken $record): bool => $record->tokenable_type === User::class)
                                ->pluck('tokenable_id')
                                ->unique()
                                ->intersect($reachableUserIds);

                            if ($users->isEmpty()) {
                                Notification::make()
                                    ->title(__('filament.api_token_none_reachable'))
                                    ->warning()
                                    ->send();

                                return;
                            }

                            ApiToken::query()
                                ->whereIn('tokenable_id', $users)
                                ->where('tokenable_type', User::class)
                                ->delete();

                            Notification::make()
                                ->title(__('filament.api_token_user_revoked'))
                                ->success()
                                ->send();
                        }),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    /**
     * Consulta base precargando `tokenable`. SuperAdmin ve todos los tokens;
     * Admin únicamente ve sus propios tokens.
     *
     * @return Builder<ApiToken>
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('tokenable');

        if (auth()->user()?->isSuperAdmin() === true) {
            return $query;
        }

        return $query
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', auth()->id() ?? 0);
    }

    /**
     * Usuarios cuyos tokens puede gestionar el administrador autenticado (incluye papelera para SuperAdmin).
     *
     * @return Collection<int, User>
     */
    protected static function manageableUsers(): Collection
    {
        if (auth()->user()?->isSuperAdmin() === true) {
            return User::withTrashed()->orderBy('name')->get(['id', 'name']);
        }

        return User::query()
            ->whereKey(auth()->id() ?? 0)
            ->get(['id', 'name']);
    }

    /**
     * Administradores activos elegibles para emitir tokens de ingesta.
     * SuperAdmin puede emitir para cualquier administrador activo; Admin solo para sí mismo.
     *
     * @return Collection<int, User>
     */
    protected static function manageableAdminUsers(): Collection
    {
        $query = User::query()
            ->where('is_active', true)
            ->whereIn('role', [Role::SuperAdmin->value, Role::Admin->value])
            ->orderBy('name');

        if (auth()->user()?->isSuperAdmin() !== true) {
            $query->whereKey(auth()->id() ?? 0);
        }

        return $query->get(['id', 'name']);
    }

    /**
     * Páginas del recurso (solo listado y creación; los tokens no se editan, se revocan).
     *
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListApiTokens::route('/'),
            'create' => CreateApiToken::route('/create'),
        ];
    }
}
