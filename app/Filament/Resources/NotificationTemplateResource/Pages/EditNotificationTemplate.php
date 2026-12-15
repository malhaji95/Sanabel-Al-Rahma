<?php

namespace App\Filament\Resources\NotificationTemplateResource\Pages;

use App\Filament\Resources\NotificationTemplateResource;
use App\Models\NotificationTemplate;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

/**
 * The form is filled with the text as it is sent, default or edited, and a
 * text saved as the default is stored as null, so it keeps following the
 * default if that changes.
 */
class EditNotificationTemplate extends EditRecord
{
    protected static string $resource = NotificationTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            NotificationTemplateResource::restoreAction(Actions\Action::class)
                ->after(fn () => $this->fillForm()),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var NotificationTemplate $record */
        $record = $this->getRecord();

        $data['subject'] = $record->subjectText();
        $data['body'] = $record->bodyText();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var NotificationTemplate $record */
        $record = $this->getRecord();

        $subject = trim((string) ($data['subject'] ?? ''));
        $body = trim((string) ($data['body'] ?? ''));
        $channels = array_values(array_intersect(NotificationTemplate::CHANNELS, (array) ($data['channels'] ?? [])));

        if ($record->mandatory()) {
            $channels = array_values(array_unique(['in_app', ...$channels]));
        }

        if ($record->byGiver()) {
            $channels = array_values(array_intersect($channels, ['sms']));
        }

        return [
            'subject' => $subject === $record->defaultSubject() ? null : $subject,
            'body' => $body === $record->defaultBody() ? null : $body,
            // A security template is never switched off (docs/07-decisions.md).
            'enabled' => $record->mandatory() ? true : (bool) ($data['enabled'] ?? false),
            'channels' => $channels,
        ];
    }
}
