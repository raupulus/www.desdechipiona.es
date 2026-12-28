<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SocialPublicationResource\Pages;

use App\Filament\Admin\Resources\SocialPublicationResource;
use Filament\Resources\Pages\ListRecords;

class ListSocialPublications extends ListRecords
{
    protected static string $resource = SocialPublicationResource::class;
}
