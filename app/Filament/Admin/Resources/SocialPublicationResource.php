<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Enums\SocialChannel;
use App\Enums\SocialPublicationStatus;
use App\Models\SocialPublication;
use App\Services\SocialPublishing\SocialPublicationService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Recurso Filament para supervisar la cola y el historial de difusión automática en redes sociales.
 * Permite revisar errores, enviar de inmediato, reintentar envíos fallidos y cancelar pendientes.
 */
class SocialPublicationResource extends Resource
{
    protected static ?string $model = SocialPublication::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-megaphone';

    protected static ?int $navigationSort = 7;

    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::whereIn('status', [
            SocialPublicationStatus::Pending->value,
            SocialPublicationStatus::Failed->value,
        ])->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $hasFailed = static::getModel()::where('status', SocialPublicationStatus::Failed->value)->exists();

        return $hasFailed ? 'danger' : 'warning';
    }

    public static function getModelLabel(): string
    {
        return __('filament.social_publication');
    }

    public static function getPluralModelLabel(): string
    {
        return __('filament.social_publications');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_system');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Precarga siempre la relación polimórfica `publishable` para tabla, detalle y acciones
     * evitando `LazyLoadingViolationException` en desarrollo y tests.
     *
     * @return Builder<SocialPublication>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('publishable');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->schema([
            TextEntry::make('content_type_label')
                ->label(__('filament.content_type')),
            TextEntry::make('channel')
                ->label(__('filament.social_channel'))
                ->badge(),
            TextEntry::make('status')
                ->label(__('filament.status'))
                ->badge(),
            TextEntry::make('attempts')
                ->label(__('filament.attempts')),
            TextEntry::make('content_title')
                ->label(__('filament.title'))
                ->columnSpanFull(),
            TextEntry::make('scheduled_for')
                ->label(__('filament.scheduled_for'))
                ->dateTime('d/m/Y H:i'),
            TextEntry::make('published_at')
                ->label(__('filament.sent_at'))
                ->dateTime('d/m/Y H:i')
                ->placeholder('—'),
            TextEntry::make('external_id')
                ->label(__('filament.external_id'))
                ->placeholder('—'),
            TextEntry::make('external_url')
                ->label(__('filament.external_url'))
                ->url(fn (?string $state): ?string => $state, shouldOpenInNewTab: true)
                ->placeholder('—'),
            TextEntry::make('last_error')
                ->label(__('filament.error_message'))
                ->columnSpanFull()
                ->visible(fn (SocialPublication $record): bool => ! empty($record->last_error)),
            TextEntry::make('payload.preview')
                ->label(__('filament.message_preview'))
                ->columnSpanFull()
                ->placeholder('—'),
            TextEntry::make('payload.url')
                ->label(__('filament.target_url'))
                ->url(fn (?string $state): ?string => $state, shouldOpenInNewTab: true)
                ->columnSpanFull()
                ->placeholder('—'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('channel')
                    ->label(__('filament.social_channel'))
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('filament.status'))
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('content_type_label')
                    ->label(__('filament.content_type'))
                    ->badge()
                    ->color('gray'),
                Tables\Columns\TextColumn::make('content_title')
                    ->label(__('filament.title'))
                    ->limit(55)
                    ->wrap(),
                Tables\Columns\TextColumn::make('scheduled_for')
                    ->label(__('filament.scheduled_for'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                Tables\Columns\TextColumn::make('published_at')
                    ->label(__('filament.sent_at'))
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('attempts')
                    ->label(__('filament.attempts'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('external_url')
                    ->label(__('filament.external_url'))
                    ->url(fn (?string $state): ?string => $state, shouldOpenInNewTab: true)
                    ->limit(35)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('channel')
                    ->label(__('filament.social_channel'))
                    ->options(SocialChannel::class),
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('filament.status'))
                    ->options(SocialPublicationStatus::class),
            ])
            ->actions([
                ActionGroup::make([
                    ViewAction::make(),
                    Action::make('send_now')
                        ->label(__('filament.send_now'))
                        ->icon('heroicon-o-paper-airplane')
                        ->color('success')
                        ->requiresConfirmation()
                        ->visible(fn (SocialPublication $record): bool => in_array($record->status, [
                            SocialPublicationStatus::Pending,
                            SocialPublicationStatus::Failed,
                            SocialPublicationStatus::Skipped,
                        ], true))
                        ->action(function (SocialPublication $record): void {
                            $result = app(SocialPublicationService::class)->dispatchSingleNow($record);
                            if ($result->success) {
                                Notification::make()
                                    ->title(__('filament.social_sent_success'))
                                    ->success()
                                    ->send();
                            } else {
                                Notification::make()
                                    ->title(__('filament.social_sent_failed'))
                                    ->body((string) $result->error)
                                    ->danger()
                                    ->send();
                            }
                        }),
                    Action::make('requeue')
                        ->label(__('filament.requeue'))
                        ->icon('heroicon-o-arrow-path')
                        ->color('warning')
                        ->visible(fn (SocialPublication $record): bool => in_array($record->status, [
                            SocialPublicationStatus::Failed,
                            SocialPublicationStatus::Skipped,
                            SocialPublicationStatus::Processing,
                        ], true))
                        ->action(function (SocialPublication $record): void {
                            $record->update([
                                'status' => SocialPublicationStatus::Pending,
                                'attempts' => 0,
                                'last_error' => null,
                                'scheduled_for' => now(),
                            ]);

                            Notification::make()
                                ->title(__('filament.social_requeued_success'))
                                ->success()
                                ->send();
                        }),
                    Action::make('skip')
                        ->label(__('filament.mark_skipped'))
                        ->icon('heroicon-o-no-symbol')
                        ->color('gray')
                        ->visible(fn (SocialPublication $record): bool => $record->status === SocialPublicationStatus::Pending)
                        ->action(function (SocialPublication $record): void {
                            $record->update([
                                'status' => SocialPublicationStatus::Skipped,
                            ]);

                            Notification::make()
                                ->title(__('filament.status_updated'))
                                ->warning()
                                ->send();
                        }),
                    DeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                DeleteBulkAction::make(),
            ]);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => SocialPublicationResource\Pages\ListSocialPublications::route('/'),
            'view' => SocialPublicationResource\Pages\ViewSocialPublication::route('/{record}'),
        ];
    }
}
