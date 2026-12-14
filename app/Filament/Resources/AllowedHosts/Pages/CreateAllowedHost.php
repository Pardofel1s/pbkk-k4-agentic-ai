<?php

namespace App\Filament\Resources\AllowedHosts\Pages;

use App\Filament\Resources\AllowedHosts\AllowedHostResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAllowedHost extends CreateRecord
{
    protected static string $resource = AllowedHostResource::class;
}
