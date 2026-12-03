<?php

namespace App\Console\Commands;

use App\Models\Media;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * T-344 — the fingerprint of the files that were already here.
 *
 * New uploads are hashed as they are stored. The rows that predate that have
 * a null `content_hash`, and this fills them in. A command rather than part
 * of the migration because it reads every file on the disk, and a release
 * should not stop while it does.
 *
 * Safe to re-run and safe to interrupt: it only ever looks at rows that have
 * no hash yet, and writes nothing else. A file the disk cannot produce is
 * reported and left alone rather than guessed at.
 */
class HashExistingMedia extends Command
{
    protected $signature = 'sanabel:hash-media {--limit=0 : Stop after this many rows}';

    protected $description = 'Record the SHA-256 of files stored before T-344';

    public function handle(): int
    {
        $disk = Storage::disk(config('sanabel.media_disk'));
        $limit = (int) $this->option('limit');
        $done = $missing = 0;

        Media::withTrashed()
            ->whereNull('content_hash')
            ->orderBy('id')
            ->chunkById(100, function ($rows) use ($disk, $limit, &$done, &$missing) {
                foreach ($rows as $media) {
                    if (! $disk->exists($media->storage_key)) {
                        $missing++;
                        $this->warn("  missing on disk: media #{$media->getKey()}");

                        continue;
                    }

                    // Written straight: this is a derived column being filled
                    // in, not an edit anybody made, so it carries no audit row
                    // and does not move `updated_at`.
                    Media::withTrashed()->whereKey($media->getKey())->toBase()->update([
                        'content_hash' => hash('sha256', (string) $disk->get($media->storage_key)),
                    ]);

                    $done++;
                }

                return ! ($limit > 0 && $done >= $limit);
            });

        $this->info("hashed {$done} file(s)".($missing ? ", {$missing} not on the disk" : ''));

        return self::SUCCESS;
    }
}
