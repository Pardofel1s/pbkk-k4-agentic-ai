<?php

namespace App\Filament\Resources\AllowedHosts\Pages;

use App\Filament\Resources\AllowedHosts\AllowedHostResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAllowedHosts extends ListRecords
{
    protected static string $resource = AllowedHostResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
