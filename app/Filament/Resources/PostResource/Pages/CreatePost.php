<?php

namespace App\Filament\Resources\PostResource\Pages;

use App\Filament\Resources\PostResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CreatePost extends CreateRecord
{
    protected static string $resource = PostResource::class;

    /**
     * T-477 — the consent paper belongs to the post, so the post has to
     * exist before it can be filed. It is written as a draft, the paper is
     * stored against it, and then it takes the status that was asked for —
     * with the same approval and consent checks a single save would ask.
     */
    protected function handleRecordCreation(array $data): Model
    {
        $paper = PostResource::pullConsentPaper($data);

        if ($paper === null) {
            return parent::handleRecordCreation($data);
        }

        $stored = null;

        // The paper goes to the store before the post is saved; a save that
        // fails takes the Media row back with it, and the file is taken off
        // the disk here, so no private paper is left belonging to nothing.
        try {
            return DB::transaction(function () use ($data, $paper, &$stored) {
                $post = parent::handleRecordCreation(['status' => 'draft'] + $data);

                $stored = PostResource::storeConsentPaper($paper, $post);

                $post->update([
                    'consent_media_id' => $stored->getKey(),
                    'status' => $data['status'] ?? 'draft',
                ]);

                return $post;
            });
        } catch (\Throwable $e) {
            if ($stored !== null) {
                Storage::disk(config('sanabel.media_disk'))->delete($stored->storage_key);
            }

            throw $e;
        }
    }
}
