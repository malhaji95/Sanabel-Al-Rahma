<?php

namespace App\Filament\Resources\NotificationTemplateResource\Pages;

use App\Filament\Resources\NotificationTemplateResource;
use App\Models\NotificationTemplate;
use Filament\Resources\Pages\ListRecords;

class ListNotificationTemplates extends ListRecords
{
    protected static string $resource = NotificationTemplateResource::class;

    public function mount(): void
    {
        /*
         | A template added to the language file since T-480 gets its row
         | here, made by somebody who may change the rows: opening the list
         | to read it writes nothing.
         */
        if (auth()->user()?->can('update', new NotificationTemplate)) {
            NotificationTemplate::sync();
        }

        parent::mount();
    }
}
