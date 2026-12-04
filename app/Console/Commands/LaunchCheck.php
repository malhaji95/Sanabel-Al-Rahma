<?php

namespace App\Console\Commands;

use App\Models\Beneficiary;
use App\Models\ContentCard;
use App\Models\Page;
use App\Models\Post;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * T-104 — what is still demonstration, asked for by name.
 *
 * On 15 October the association asked for «تنظيف كامل لأي شيء تجريبي: DEMO،
 * أخبار تجريبية، بيانات وهمية، وأي عبارة مؤقتة مثل بانتظار النص» before the
 * final version. A promise to remember to do that is worth nothing on the
 * day; this asks the database instead, and answers with a list.
 *
 * It changes nothing. Deleting a family is forbidden outright (rule 3) and
 * emptying the demonstration is `demo:reset`, which refuses to run anywhere
 * DEMO_SEED is not set. This only looks, so it can be run against the live
 * site on the morning of the launch by anyone, as often as they like.
 *
 * It fails when it finds something, so a release pipeline can hold the door.
 */
class LaunchCheck extends Command
{
    protected $signature = 'launch:check';

    protected $description = 'List everything still demonstration or unwritten, before the association goes live';

    /** The sentence a seeded page carries until the association writes its own. */
    public const PLACEHOLDER = 'بانتظار نصّها';

    public function handle(): int
    {
        $findings = array_filter([
            $this->demoSeed(),
            $this->demoFamilies(),
            $this->placeholderPages(),
            $this->cardsWithoutArtwork(),
            $this->unwrittenNews(),
            $this->moneyHasNowhereToLand(),
            // T-361 — the two that are not about demonstration content but
            // belong to the same morning: a door anyone can open, and a lock
            // somebody turned off.
            $this->seededAdminIsStillOpen(),
            $this->twoFactorIsOff(),
        ]);

        if ($findings === []) {
            $this->info(__('sanabel.launch.clean'));

            return self::SUCCESS;
        }

        $this->warn(__('sanabel.launch.title'));
        $this->newLine();

        foreach ($findings as [$heading, $lines]) {
            $this->line('• '.$heading);

            foreach ($lines as $line) {
                $this->line('    - '.$line);
            }
        }

        $this->newLine();
        $this->error(__('sanabel.launch.not_ready', ['count' => count($findings)]));

        return self::FAILURE;
    }

    /**
     * T-361 — the first account, still answering to a password anybody knows.
     *
     * Checked by trying them rather than by reading a flag: a seeder that was
     * fixed afterwards says nothing about the row it already wrote, and the
     * row is what somebody would be signing into. Five hashes on one account
     * on the morning of a launch is a cost worth paying once.
     */
    private function seededAdminIsStillOpen(): ?array
    {
        $admin = User::withTrashed()->where('email', AdminUserSeeder::EMAIL)->first();

        if ($admin === null || ! $admin->is_active) {
            return null;
        }

        foreach (AdminUserSeeder::WEAK as $guess) {
            if (Hash::check($guess, (string) $admin->password)) {
                return [
                    __('sanabel.launch.seeded_admin', ['email' => AdminUserSeeder::EMAIL]),
                    [__('sanabel.launch.seeded_admin_fix')],
                ];
            }
        }

        return null;
    }

    /**
     * T-361 — and the second factor, which is a setting and can be off.
     *
     * It defaults to on, so finding it off means somebody turned it off: on
     * a system holding national numbers and wallets that is a line worth
     * reading before a launch rather than after one.
     */
    private function twoFactorIsOff(): ?array
    {
        if (config('sanabel.two_factor_enforced')) {
            return null;
        }

        return [__('sanabel.launch.two_factor_off'), [__('sanabel.launch.two_factor_off_fix')]];
    }

    /** The flag that lets synthetic families exist at all (rule 11). */
    private function demoSeed(): ?array
    {
        if (! config('sanabel.demo_seed')) {
            return null;
        }

        return [__('sanabel.launch.demo_seed'), [__('sanabel.launch.demo_seed_fix')]];
    }

    /**
     * Families carrying the demonstration's own file numbers.
     *
     * Counted rather than listed: rule 10 keeps a family out of a log, and
     * the number is what the question was about.
     */
    private function demoFamilies(): ?array
    {
        $count = Beneficiary::withTrashed()->where('file_number', 'like', 'DEMO-%')->count();

        return $count === 0
            ? null
            : [__('sanabel.launch.demo_families'), [__('sanabel.launch.demo_families_count', ['count' => $count])]];
    }

    /** Pages still carrying the sentence the seeder leaves for the association. */
    /*
     | T-270 — the one thing whose absence stops a donor dead.
     |
     | `TransferRouting::wallet()` answers null until the association enters
     | the wallet the money is transferred to, and every donor screen
     | handles that quietly: it shows nothing rather than a wrong number,
     | which is right. But quietly is also how it goes unnoticed, and a site
     | launched without it takes not one pound.
     |
     | Found in the general audit of 8 November, with both halves still
     | empty on a database that had been seeded, migrated and tested for two
     | months. It is on the list the association reads on the morning now.
     */
    private function moneyHasNowhereToLand(): ?array
    {
        $wallet = (array) Setting::value('platform_wallet', []);

        $missing = collect([
            'platform_wallet_number' => trim((string) ($wallet['number'] ?? '')),
            'platform_wallet_holder' => trim((string) ($wallet['holder'] ?? '')),
        ])->filter(fn (string $value) => $value === '')->keys();

        return $missing->isEmpty()
            ? null
            : [__('sanabel.launch.no_wallet'), $missing->map(
                fn (string $key) => __('sanabel.settings.keys.'.$key)
            )->all()];
    }

    private function placeholderPages(): ?array
    {
        $pages = Page::query()
            ->where('body_ar', 'like', '%'.self::PLACEHOLDER.'%')
            ->pluck('title_ar', 'slug');

        return $pages->isEmpty()
            ? null
            : [__('sanabel.launch.placeholder_pages'), $pages->map(
                fn ($title, $slug) => $title.'  /'.$slug
            )->values()->all()];
    }

    /**
     * Published cards with no picture.
     *
     * A card without one draws its icon, which is a design and not a hole —
     * but the association said on 15 October that some of them read as empty
     * frames, and the answer to that is theirs to upload. This says which.
     */
    private function cardsWithoutArtwork(): ?array
    {
        $cards = ContentCard::query()
            ->where('is_published', true)
            ->whereIn('block', ['feature', 'tile', 'partner'])
            ->whereNull('image')
            ->get();

        return $cards->isEmpty()
            ? null
            : [__('sanabel.launch.cards_without_image'), $cards->map(
                fn (ContentCard $card) => $card->title_ar.'  ('.$card->block.')'
            )->all()];
    }

    /** News the demonstration wrote, still published. */
    private function unwrittenNews(): ?array
    {
        $posts = Post::query()
            ->where('is_published', true)
            ->where(fn ($query) => $query
                ->where('title_ar', 'like', '%تجريب%')
                ->orWhere('body_ar', 'like', '%تجريب%')
                ->orWhere('body_ar', 'like', '%'.self::PLACEHOLDER.'%'))
            ->pluck('title_ar');

        return $posts->isEmpty()
            ? null
            : [__('sanabel.launch.demo_news'), $posts->all()];
    }
}
