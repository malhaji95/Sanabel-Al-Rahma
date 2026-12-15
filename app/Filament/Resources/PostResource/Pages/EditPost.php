<?php

namespace App\Filament\Resources\PostResource\Pages;

use App\Filament\Resources\PostResource;
use App\Models\Media;
use App\Models\Post;
use App\Services\AuditTrail;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EditPost extends EditRecord
{
    protected static string $resource = PostResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),

            /*
             | T-477 — the signed consent is a private paper: opened by the
             | staff who edit the post, through a five-minute link made when
             | it is asked for, and written down as it is handed out, as the
             | refund proof is.
             */
            Actions\Action::make('consent_paper')
                ->label(__('sanabel.post.consent_open'))
                ->icon('heroicon-o-document-check')
                ->color('gray')
                ->visible(fn () => $this->consentPaper()?->isServable() ?? false)
                ->action(function () {
                    $paper = $this->consentPaper();
                    $url = $paper->signedUrl();

                    AuditTrail::downloaded($paper, auth()->user(), [
                        'kind' => $paper->kind,
                        'owner_type' => class_basename($this->record),
                        'owner_id' => $this->record->getKey(),
                    ]);

                    return redirect()->away($url);
                }),
        ];
    }

    /** T-477 — a replaced paper is filed before the post points at it. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $paper = PostResource::pullConsentPaper($data);

        if ($paper === null) {
            return parent::handleRecordUpdate($record, $data);
        }

        $stored = null;

        // As on create: a save that fails leaves no stored file behind.
        try {
            return DB::transaction(function () use ($record, $data, $paper, &$stored) {
                $stored = PostResource::storeConsentPaper($paper, $record);
                $data['consent_media_id'] = $stored->getKey();

                return parent::handleRecordUpdate($record, $data);
            });
        } catch (\Throwable $e) {
            if ($stored !== null) {
                Storage::disk(config('sanabel.media_disk'))->delete($stored->storage_key);
            }

            throw $e;
        }
    }

    private function consentPaper(): ?Media
    {
        /** @var Post $post */
        $post = $this->record;

        return $post->consent_media_id ? Media::find($post->consent_media_id) : null;
    }
}
