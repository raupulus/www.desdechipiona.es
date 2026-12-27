<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\ApiTokenResource\Pages;

use App\Filament\Admin\Resources\ApiTokenResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

/**
 * Página de listado y revocación de tokens de API en el panel admin.
 */
class ListApiTokens extends ListRecords
{
    protected static string $resource = ApiTokenResource::class;

    /**
     * Acciones de cabecera de la página.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
