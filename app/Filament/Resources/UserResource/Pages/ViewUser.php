<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Resources\Pages\ViewRecord;

/** T-472 — the account read by those who may stop it and edit nothing. */
class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;
}
