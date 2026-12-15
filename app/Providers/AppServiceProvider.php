<?php

namespace App\Providers;

use App\Models\AuditLog;
use App\Models\ContentCard;
use App\Models\NotificationTemplate;
use App\Models\OfficialHoliday;
use App\Models\Setting;
use App\Payments\ManualDriver;
use App\Payments\PaymentGateway;
use App\Services\AmbassadorAttribution;
use App\Services\Features;
use App\Services\SocialLinks;
use App\Services\TransferRouting;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as ViewView;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // T-458 — Livewire's uploads on a server that disables tmpfile().
        require_once app_path('Support/livewire-tmpfile.php');

        // Rule 7 — one PaymentGateway interface, one ManualDriver.
        $this->app->bind(PaymentGateway::class, ManualDriver::class);

        // Shared so the two routing settings are read once for a whole donor
        // list rather than once per card.
        $this->app->singleton(TransferRouting::class);

        // T-485 — a code typed on a donation form reaches the donation
        // recorded in the same request, and no other.
        $this->app->scoped(AmbassadorAttribution::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Every page is right-to-left Arabic, with the months written the way
        // they are written in Syria — see config('sanabel.date_locale').
        $dateLocale = fn () => Carbon::setLocale(config('sanabel.date_locale', config('app.locale')));

        $dateLocale();

        /*
         | T-148 — and again whenever the application's locale is set.
         |
         | Setting it moves Carbon with it, and Livewire sets it on every
         | update: it carries the locale in the component's memo and restores
         | it before the component runs. So the first paint of a page said
         | «تشرين الأول» and everything after the donor's first click said
         | «أكتوبر» — two names for one month on one screen, neither of them
         | chosen here.
         |
         | The interface locale and the month names are two settings, and this
         | keeps them two: `ar` for the strings, `ar_SY` for the calendar.
         */
        Event::listen(LocaleUpdated::class, $dateLocale);

        // A native date input is rendered by the browser, in the browser's own
        // locale and direction: an Arabic page showed 'mm/dd/yyyy'. Filament's
        // own picker follows the page instead. DatePicker extends
        // DateTimePicker, so one registration covers both; the format is chosen
        // per instance rather than in a second callback, whose ordering against
        // this one would decide whether a date-only field grew a '00:00'.
        DateTimePicker::configureUsing(fn (DateTimePicker $picker) => $picker
            ->native(false)
            ->displayFormat($picker instanceof DatePicker ? 'd/m/Y' : 'd/m/Y H:i'));

        /*
         | T-60 — AUTH-04. Filament's own default page-size list offers "all",
         | which on the families or the donations table means one click pulls
         | every row the account can reach into a single response. Every list
         | is paginated (CLAUDE.md §5), so the cap belongs here rather than in
         | twenty table definitions, and a table that wants its own sizes still
         | sets them.
         */
        Table::configureUsing(fn (Table $table) => $table
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25));

        /*
         | T-413 — one definition of a picture the association uploads for the
         | public site: a campaign, a banner, a news item, a content card, a
         | gift card, the media kit, a page section.
         |
         | Eight fields carried the same three lines and the same 4 MB
         | ceiling, which turned away an ordinary phone photograph before
         | anything was sent, and sent the ones it let through at full size
         | over 4G. Here the picture is shrunk in the browser first — its long
         | edge brought down, never up — so what crosses the network is a
         | fraction of the original (see config/sanabel.php for the figures
         | measured, and for why the ceiling is ten megabytes and not twelve).
         | The types stay the three rasters T-249 named.
         */
        FileUpload::macro('artwork', function (): FileUpload {
            /** @var FileUpload $this */
            $edge = (string) config('sanabel.media.artwork_long_edge');

            return $this
                ->image()
                ->acceptedFileTypes(config('sanabel.media.artwork_types'))
                ->maxSize((int) config('sanabel.media.artwork_max_kb'))
                ->imageResizeMode('contain')
                ->imageResizeTargetWidth($edge)
                ->imageResizeTargetHeight($edge)
                ->imageResizeUpscale(false);
        });

        /*
         | T-413 — «لازم يظهر رسائل خطأ بكل خطأ ظهر», 13 December.
         |
         | Every panel, every page: the script that keeps an upload, or any
         | other request, from failing in silence. See the view for what it
         | catches and why each case was silent before.
         */
        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): ViewView => view('filament.components.upload-guard'),
        );

        /*
         | T-414 — and on every panel, the reason an account limited to a
         | region with none chosen sees empty lists. Drawn only for that
         | account; see the view.
         */
        FilamentView::registerRenderHook(
            PanelsRenderHook::TOPBAR_BEFORE,
            fn (): ViewView => view('filament.components.region-unassigned'),
        );

        /*
         | T-446 — the bell, on every panel: the signed-in account's own
         | in-app notices, which nothing showed before.
         */
        FilamentView::registerRenderHook(
            PanelsRenderHook::GLOBAL_SEARCH_AFTER,
            fn (): ViewView => view('filament.components.inbox-bell'),
        );

        $this->registerRateLimits();

        /*
         | T-66 — Livewire registers its own update route, so the limit is put
         | on it here rather than in routes/web.php. 'web' is kept, because
         | dropping it would take the session and the CSRF check with it.
         */
        Livewire::setUpdateRoute(fn ($handle) => Route::post('/livewire/update', $handle)
            ->middleware(['web', 'throttle:livewire'])
            ->name('livewire.update'));

        /*
         | T-440 — with APP_DEBUG off, Livewire answers a TypeError thrown by a
         | component's method with a bare 419 and reports nothing: the error
         | that left the campaign picture at «يتم الرفع 100%» (a server that
         | cannot open PHP's temporary file makes Livewire's _finishUpload
         | throw one, measured) reached no log at all, and the screen said the
         | page had expired. Reported here, before Livewire swallows it, so
         | storage/logs/laravel.log names it. With debug on Livewire rethrows it
         | and Laravel reports it already, so it is not reported twice.
         */
        Livewire::listen('exception', function ($component, \Throwable $e) {
            if ($e instanceof \TypeError && ! config('app.debug')) {
                report($e);
            }
        });

        /*
         | T-89 — the public bar and the footer are rows the association edits,
         | and every page draws them. One query per render, over eleven rows on
         | an index; the alternative was repeating the links in the template
         | and asking them to call us to change one.
         */
        View::composer('layouts.app', function (ViewView $view) {
            $links = ContentCard::published()
                ->whereIn('block', ['nav_link', 'footer_link'])
                ->orderBy('sort_order')->orderBy('id')
                ->get()
                ->groupBy('block');

            /*
             | T-355 — and not the ones leading into a door the association
             | has closed. A heading that outlives its page is the whole
             | reason a flag has to do more than hide a heading.
             */
            $view->with([
                // T-430 — a heading switched on before its page has a link is
                // not drawn as a link to nowhere.
                'navLinks' => Features::drawable($links->get('nav_link', collect()))
                    ->filter(fn (ContentCard $link) => filled($link->link))
                    ->values(),
                'footerLinks' => Features::drawable($links->get('footer_link', collect())),
                /*
                 | T-408 — the association's own accounts and its own licence,
                 | in the band that closes every page. Settings are loaded once
                 | per request, so these cost no query of their own.
                 */
                'socialLinks' => SocialLinks::drawable(),
                'legalName' => trim((string) Setting::value(
                    'association_legal_name',
                    config('sanabel.setting_defaults.association_legal_name')
                )),
                'licenceNo' => trim((string) Setting::value(
                    'association_licence_no',
                    config('sanabel.setting_defaults.association_licence_no')
                )),
                // T-439 — the decision's date, the third part of the sentence.
                'licenceDate' => trim((string) Setting::value(
                    'association_licence_date',
                    config('sanabel.setting_defaults.association_licence_date')
                )),
            ]);
        });

        /*
         | T-355 — `@feature('gift')` around a link written into a template.
         |
         | The rows above are filtered by their own destination; a button
         | typed into a page has no row to read, so it says which door it
         | belongs to.
         |
         | T-428 — and, where the template has a family in hand, the family's
         | region, so a door piloted in one area opens on that area's files.
         */
        Blade::if('feature', fn (string $feature, ?int $region = null) => Features::enabled($feature, $region));

        /*
         | T-362 — a worker is not a request, and three memos believed it was.
         |
         | Each of these is a value read once and kept for the length of a
         | process, which is exactly right for a web request: the process ends
         | and the memo dies with it. A worker does not end. `queue:work` runs
         | for hours, and each of the three was answering a job at four in the
         | afternoon with what it had read at nine in the morning:
         |
         |   · the audit log's request id (T-360) — every row from every job
         |     carried one id, so a day of unrelated work read as a single
         |     act. Worse than no id, because an id that is wrong is one
         |     somebody believes.
         |   · the holiday calendar (T-358) — a deadline computed without the
         |     holiday somebody entered that morning.
         |   · the settings (long before either) — a feature flag closed from
         |     the panel, an approval ceiling raised, a reference amount
         |     changed: none of them reaching queued work until the worker was
         |     restarted. That one is not new and is fixed here because it is
         |     the same defect, in the same hook, found in the same reading.
         |
         | One line, because the answer to all three is the same: a job is its
         | own act and starts with nothing remembered.
         */
        Queue::before(function () {
            AuditLog::forgetRequestId();
            OfficialHoliday::forget();
            Setting::forgetLoaded();
            // T-480 — the templates' rows, held the same way.
            NotificationTemplate::forget();
        });

        // Rule 3 — nothing is hard-deleted. Guarded here as well as in the policies.
        Model::preventLazyLoading(false);
    }

    /**
     * T-57 — APP-04 and IAM-03 of the security roadmap.
     *
     * Before this, one route in the whole application was rate limited. Every
     * limit is keyed to the signed-in account where there is one and to the
     * address otherwise, so one noisy delegate cannot spend the association's
     * whole allowance, and an unauthenticated caller is counted on its own.
     *
     * The numbers are config, not code, so a limit is raised without a deploy.
     */
    private function registerRateLimits(): void
    {
        $limits = config('sanabel.security.rate_limits');

        $byActor = fn (Request $request) => $request->user()?->id ?: $request->ip();

        // Reads.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute($limits['api'])->by($byActor($request)));

        // Writes: a basket hold, a declared transfer, an approval.
        RateLimiter::for('api-write', fn (Request $request) => Limit::perMinute($limits['api_write'])->by($byActor($request)));

        // A field app coming back online pushes its queued visits in a burst.
        RateLimiter::for('sync', fn (Request $request) => Limit::perMinute($limits['sync'])->by($byActor($request)));

        // The one route that takes a national ID (T-38).
        RateLimiter::for('national-id', fn (Request $request) => Limit::perMinute($limits['national_id'])->by($byActor($request)));

        // T-385 — ShamCash knocking. Keyed on the address, because the caller
        // is their server and never signs in.
        RateLimiter::for('shamcash', fn (Request $request) => Limit::perMinute($limits['shamcash_callback'])->by($request->ip()));

        /*
         | T-66 — the Livewire endpoint. T-57 put a limit on every api/ route
         | and a test held it there, but the browser does not write through
         | api/: the donor portal, the family portal and every panel screen
         | write through /livewire/update, and the public case list reaches it
         | without signing in. It was the one unthrottled write path left.
         */
        RateLimiter::for('livewire', fn (Request $request) => Limit::perMinute($limits['livewire'])->by($byActor($request)));

        /*
         | The public login form, which had no limit at all. Keyed on the email
         | being tried as well as the address, so guessing at one account is
         | counted separately from an address trying many — and the hourly cap
         | is what stops a slow trickle that stays under the per-minute one.
         */
        RateLimiter::for('login', function (Request $request) use ($limits) {
            $key = mb_strtolower((string) $request->input('email')).'|'.$request->ip();

            return [
                Limit::perMinute($limits['login'])->by($key),
                Limit::perHour($limits['login_per_hour'])->by($key),
            ];
        });

        /*
         | T-337 — the donor's registration form. Keyed on the address alone:
         | the login's key carries the email because one person guessing at
         | one account is the thing being counted there, and here the thing
         | being counted is one address writing many accounts, each with an
         | email nobody has used before.
         */
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute($limits['register'])->by((string) $request->ip()),
            Limit::perHour($limits['register_per_hour'])->by((string) $request->ip()),
        ]);

        /*
         | T-442 — the family's activation link. By the address alone: the
         | token is in the path, and a key carrying it would count each guessed
         | token separately — the very thing being limited.
         */
        RateLimiter::for('activation', fn (Request $request) => [
            Limit::perMinute($limits['activation'])->by('activation-minute|'.$request->ip()),
            Limit::perHour($limits['activation_per_hour'])->by('activation-hour|'.$request->ip()),
        ]);
    }
}
