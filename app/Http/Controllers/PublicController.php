<?php

namespace App\Http\Controllers;

use App\Filament\Pages\ManageSettings;
use App\Http\Middleware\EnsureFeatureIsOpen;
use App\Http\Resources\MaskedCaseResource;
use App\Models\Banner;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\ContentCard;
use App\Models\Donation;
use App\Models\Gift;
use App\Models\Page;
use App\Models\Post;
use App\Models\Scopes\RegionScope;
use App\Models\Setting;
use App\Models\Volunteer;
use App\Models\VolunteerHour;
use App\Models\VolunteerOpportunity;
use App\Services\CoverageService;
use App\Services\DonorCaseList;
use App\Services\Features;
use App\Services\PlatformStats;
use App\Services\QrCode;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** T-36 — the public site, driven entirely by CMS rows an admin edits. */
class PublicController extends Controller
{
    public function __construct(
        private readonly CoverageService $coverage,
    ) {}

    public function home(): View
    {
        // The three most urgent published cases, masked like every donor view
        // and held for a minute like the rest of the list (T-87).
        $urgent = collect(
            app(DonorCaseList::class)->page('monthly', null, 1, 3, withCovered: false)['cards']
        );

        $campaigns = Campaign::where('is_published', true)
            ->where('status', 'active')
            ->with('beneficiary')
            // T-431 — two screens of four on a desktop, so the band has
            // somewhere to move to.
            ->orderByDesc('id')->take(8)->get();

        // T-431 — how often the band moves by itself, in milliseconds; 0 when
        // the association has switched the motion off.
        //
        // T-447 — held to the settings screen's own range: a value written
        // another way (the database, an import) cannot spin the band every
        // millisecond, or stand it still while the switch says it moves.
        [$fewest, $most] = ManageSettings::RANGES['campaigns_autoplay_seconds'];

        $campaignAutoplayMs = Setting::value('campaigns_autoplay', config('sanabel.setting_defaults.campaigns_autoplay'))
            ? 1000 * max($fewest, min($most, (int) Setting::value('campaigns_autoplay_seconds', config('sanabel.setting_defaults.campaigns_autoplay_seconds'))))
            : 0;

        /*
         | T-89 — every band of the page is a row the association edits, and
         | the page draws whatever it finds. One query for all of them: four
         | bands of a handful of cards each.
         */
        $cards = ContentCard::published()
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->groupBy('block');

        return view('public.home', [
            // The hero slides. Banners already carry a picture, a title, a
            // line and a destination, so the carousel is what they were for.
            'banners' => Banner::where('is_published', true)->orderBy('sort_order')->get(),
            'posts' => Post::where('is_published', true)->orderByDesc('published_at')->take(2)->get(),
            /*
             | T-355 — a closed door draws nothing of its own. The band is
             | emptied rather than hidden by a second condition in the page:
             | the page already draws nothing when there is nothing. The
             | `/campaigns` page itself is shut by the route.
             */
            'campaigns' => Features::enabled('campaigns') ? $campaigns : collect(),
            'campaignAutoplayMs' => $campaignAutoplayMs,
            'monthlyFunding' => $this->monthlyFunding($campaigns),
            'cases' => $urgent,
            // T-228 — whether there is a sponsorships page to send anybody
            // to. Empty when the association has closed the words, or when
            // no published file carries one of the kinds.
            'sponsorshipDoors' => Features::enabled('sponsorships')
                ? app(DonorCaseList::class)->sponsorshipDoors()
                : collect(),
            'stats' => app(PlatformStats::class)->all(),
            'features' => Features::drawable($cards->get('feature', collect())),
            'tiles' => Features::drawable($cards->get('tile', collect())),
            'advantages' => Features::drawable($cards->get('advantage', collect())),
            /*
             | T-327 — the six doors of «تعرّف علينا» and the four questions
             | the approved page puts on the front. Both are rows in the same
             | query as every other band, so neither costs a trip of its own.
             */
            'aboutTiles' => Features::drawable($cards->get('about_tile', collect())),
            'homeFaq' => Features::drawable($cards->get('faq_home', collect())),
            /*
             | T-494 — the volunteer path's band, under the health path's. The
             | content manager's row, drawn only once it carries a picture:
             | the association sends the artwork, and a band without it would
             | be a heading over nothing.
             */
            'volunteerBanner' => Features::drawable($cards->get('volunteer_banner', collect()))
                ->first(fn (ContentCard $card) => $card->imageUrl() !== null),
            // Its join button waits for the volunteer page too: while that
            // page says «قيد التجهيز», nobody is asked to join.
            'volunteerPagePreparing' => (bool) Page::where('slug', 'volunteer')->value('is_preparing'),
            /*
             | T-495 — «أطلق حملتك», under the volunteer path's band and in its
             | shape: the same kind of row, drawn once it carries a picture.
             | It belongs to the campaigns door, so it goes when فزعة does,
             | wherever the content manager has pointed it.
             */
            'launchCampaignBanner' => Features::enabled('campaigns')
                ? Features::drawable($cards->get('launch_campaign_banner', collect()))
                    ->first(fn (ContentCard $card) => $card->imageUrl() !== null)
                : null,
            // The two cards at the foot of the page: the association's own
            // words, on pages it already edits.
            'about' => Page::where('slug', 'about')->where('is_published', true)->first(),
            'shariaBoard' => Page::where('slug', 'sharia-board')->where('is_published', true)->first(),
        ]);
    }

    public function page(Request $request, string $slug): View|Response
    {
        // T-478 — a page a door owns closes with it, as the door's routes do.
        if (($door = Features::closedDoor('/'.$slug)) !== null) {
            return EnsureFeatureIsOpen::closed($request, $door);
        }

        $page = Page::where('slug', $slug)->where('is_published', true)->firstOrFail();

        return view('public.page', [
            'page' => $page,
            // T-113 — loaded here rather than from the template, so the page
            // costs one more query however many sections it carries.
            'sections' => $page->publishedSections()->get(),
            // T-494 — the volunteer path's page is built from the system too.
            'volunteerPath' => $slug === 'volunteer' ? $this->volunteerPath() : null,
        ]);
    }

    /**
     * T-494 — «وتكون الصفحة الداخلية شاملة للتسجيل والفرص التطوعية والحملات
     * والمبادرات المتاحة للتبرع، ودعم المسار بشكل عام، والدورات والإنجازات
     * وقياس الأثر، بالربط مع المنظومة نفسها», 16 December.
     *
     * Public fields only: an opportunity is a public place and a time, a
     * campaign is its card, and the achievements are four totals with no
     * name behind any of them. Read for the whole governorate whoever is
     * signed in, as a visitor reads it.
     *
     * @return array<string,mixed>
     */
    private function volunteerPath(): array
    {
        $campaignsOpen = Features::enabled('campaigns');
        $registrationOpen = Features::enabled('volunteering');
        $supportId = (int) Setting::value('volunteer_support_campaign_id');

        $minutes = (int) VolunteerHour::query()->where('status', 'approved')->sum('minutes');

        return [
            'registrationOpen' => $registrationOpen,
            // Listed only while the door is open: an opportunity nobody can
            // apply to yet is not offered.
            'opportunities' => $registrationOpen
                ? VolunteerOpportunity::withoutGlobalScope(RegionScope::class)
                    ->where('status', 'published')
                    ->where('starts_at', '>', now())
                    ->with('region')
                    ->withCount(['applications as accepted_count' => fn ($q) => $q->where('status', 'accepted')])
                    ->orderBy('starts_at')
                    ->take(6)
                    ->get()
                : collect(),
            'campaigns' => $campaignsOpen
                ? Campaign::where('path', 'volunteer')->where('is_published', true)->where('status', 'active')
                    ->orderByDesc('id')->take(6)->get()
                : collect(),
            'supportCampaign' => $campaignsOpen && $supportId > 0
                ? Campaign::whereKey($supportId)->where('is_published', true)->where('status', 'active')->first()
                : null,
            'impact' => [
                'volunteers' => Volunteer::withoutGlobalScope(RegionScope::class)->where('status', 'accepted')->count(),
                'hours' => round($minutes / 60, 1),
                'opportunities' => VolunteerOpportunity::withoutGlobalScope(RegionScope::class)
                    ->whereIn('status', ['published', 'closed'])
                    ->where('ends_at', '<=', now())
                    ->count(),
                'campaigns' => Campaign::where('path', 'volunteer')
                    ->where('is_published', true)
                    ->whereIn('status', ['funded', 'awaiting_execution', 'completed'])
                    ->count(),
            ],
        ];
    }

    public function news(): View
    {
        return view('public.news', [
            'posts' => Post::where('is_published', true)->orderByDesc('published_at')->paginate(10),
        ]);
    }

    public function post(string $slug): View
    {
        return view('public.post', [
            'post' => Post::where('slug', $slug)->where('is_published', true)->firstOrFail(),
        ]);
    }

    /**
     * The same article page, for a piece that has not gone out yet. Only an
     * account that may manage content gets it, so a draft is not readable by
     * anyone who guesses the slug.
     */
    public function previewPost(Request $request, string $slug)
    {
        abort_unless($request->user()?->can_('manage_cms'), 403, __('sanabel.permissions.denied'));

        return view('public.post', [
            'post' => Post::where('slug', $slug)->firstOrFail(),
            'isPreview' => true,
        ]);
    }

    /**
     * One published family file, as a donor sees it: the same masked card the
     * list draws, on an address that can be shared. A file that is covered or
     * no longer published still answers, saying so and offering others, rather
     * than taking a donation it cannot use.
     */
    public function case(string $fileNumber): View
    {
        $case = Beneficiary::published()
            ->with(['region', 'members', 'housing', 'healthRecords', 'association', 'debts', 'assets', 'livestock'])
            ->where('file_number', $fileNumber)
            ->first();

        $coverage = app(CoverageService::class);

        /*
         | T-83 — a shared link whose month has just been answered is not a
         | dead end any more: once the next month opens, the page offers that
         | month instead. It closes only when there is no open month left to
         | fund, or when what is left of the one there is is already held.
         */
        $month = $case ? $coverage->fundableMonth($case) : null;
        $closed = $case === null
            || $month === null
            || $coverage->remainingNeed($case, month: $month) <= 0;

        return view('public.case', [
            'card' => $case ? (new MaskedCaseResource($case, month: $month))->resolve() : null,
            'closed' => $closed,
            // T-428 — for the door check on the page only, beside the masked
            // card and never inside it, and never drawn.
            'caseRegionId' => $case?->region_id,
            // Something else to give to, so a finished link is not a dead end.
            // The same three the home page shows, from the same held list.
            'alternatives' => $closed
                ? collect(app(DonorCaseList::class)->page('monthly', null, 1, 3, withCovered: false)['cards'])
                : collect(),
        ]);
    }

    public function campaigns(Request $request): View
    {
        /*
         | T-483 — «ضروري نحتاج امكانية البحث برقم الملف في الحالات و الكفالات،
         | و الفزعات», 15 December.
         |
         | A campaign answers to the two numbers its card shows. Its own, which
         | the card has called «رقم الملف» since T-406 — so a door («فزعة
         | عامة») is found by its SWB number and by nothing else. And its
         | family's, only where this page already shows that one: a published
         | family, with the association's switch open on the family's block
         | under the card. A family that is not published answers exactly as a
         | number nobody holds. Matched in PHP, so both engines agree.
         */
        $file = Beneficiary::normaliseFileSearch($request->query('file'));

        $listed = fn () => Campaign::where('is_published', true)
            ->whereIn('status', ['active', 'funded', 'awaiting_execution']);

        $campaigns = $listed()
            ->when($file !== '', fn ($query) => $query->where(fn ($either) => $either
                ->whereIn('id', $this->campaignsNumbered($listed(), $file))
                ->orWhereIn('beneficiary_id', $this->familiesNumbered($file))))
            ->with('beneficiary')
            ->orderByDesc('id')
            ->paginate(12)
            ->withQueryString();

        return view('public.campaigns', [
            'campaigns' => $campaigns,
            // As typed, for the box; the search itself reads the normalised one.
            'file' => $file === '' ? '' : $request->string('file')->trim()->limit(40, '')->value(),
            'searching' => $file !== '',
            'monthlyFunding' => $this->monthlyFunding($campaigns->getCollection()),
        ]);
    }

    /**
     * One campaign, with room for the whole of what the association wrote.
     *
     * T-117 — the card clamps the text to three lines, because a card must.
     * So the story had nowhere to be read: the association could type it and
     * no donor could reach past the third line of it. The page draws the same
     * card with the clamp off, which is why a figure on it can never disagree
     * with the figure on the list.
     *
     * An unpublished campaign is not here. A closed one is: a link that has
     * been shared should say what happened rather than stop answering.
     */
    public function campaign(Campaign $campaign): View
    {
        abort_unless($campaign->is_published, 404);

        $campaign->load('beneficiary');

        return view('public.campaign', [
            'campaign' => $campaign,
            // An Eloquent collection, not a plain one: the block below
            // eager-loads the family it reads, and only Eloquent can.
            'monthly' => $this->monthlyFunding($campaign->newCollection([$campaign]))[$campaign->id] ?? null,
        ]);
    }

    /**
     * T-241 — the gift card itself, read at its own private address.
     *
     * Open to anybody who holds the link, because the recipient has no
     * account and was never asked for one. What the page carries is the two
     * names, the design, and the amount only where the donor said to show
     * it. Never the recipient's number, never a family, never a file.
     *
     * A card that has not been issued is a 404 rather than a message: the
     * transfer behind it is not verified yet, and a page that says «soon»
     * is a page that confirms the token is real.
     */
    public function giftCard(string $token): View
    {
        $gift = Gift::query()
            ->where('token', $token)
            ->where('status', 'issued')
            ->with(['card', 'campaign'])
            ->first();

        abort_unless($gift, 404);

        /*
         | T-251 — the QR the card prints points back at this very page, so
         | anybody holding the card can satisfy themselves it is real. Drawn
         | from our own QR service (T-119), which was written rather than
         | installed and never sends anything anywhere.
         |
         | The matrix goes to the page as well as the drawing, because the
         | download below redraws the code onto a canvas and cannot read it
         | back out of an image.
         */
        $qr = app(QrCode::class);
        $url = route('gift.card', ['token' => $gift->token]);

        return view('public.gift-card', [
            'gift' => $gift,
            'qrSvg' => $qr->svg($url, moduleSize: 4, quietZone: 2),
            'qrMatrix' => array_map(
                fn (array $row) => array_map(fn (bool $dark) => $dark ? 1 : 0, $row),
                $qr->matrix($url),
            ),
            'legalName' => trim((string) Setting::value(
                'association_legal_name',
                config('sanabel.setting_defaults.association_legal_name')
            )),
            'licenceNo' => trim((string) Setting::value(
                'association_licence_no',
                config('sanabel.setting_defaults.association_licence_no')
            )),
            'website' => trim((string) Setting::value(
                'association_website',
                config('sanabel.setting_defaults.association_website')
            )),
        ]);
    }

    /*
     | T-262 — «عرض للمتبرع ايصال عند التبرع», 8 November.
     |
     | Read by a token, like the gift card and for the same reason: a guest
     | donation has no account to open it from, and the address of one
     | receipt must say nothing about anybody else's.
     |
     | A reversal row has no page. It is the association's own correcting
     | entry (rule 5), not a donation anybody made, and a second receipt for
     | money that was handed over once would be a receipt that lies about
     | how much was given. The original says «معكوس» on its own page, which
     | is where a donor would look.
     |
     | What is never on it: a family, a file number, a wallet, or anything
     | else rule 2 keeps off a donor's screen. Whom the money reached is the
     | donor's own page behind their account, not a link that gets forwarded.
     */
    public function donationReceipt(string $token): View
    {
        $donation = Donation::query()
            ->where('receipt_token', $token)
            ->whereNull('reversal_of_id')
            ->with('donor')
            ->first();

        abort_unless($donation, 404);

        $qr = app(QrCode::class);
        $url = route('donation.receipt', ['token' => $donation->receipt_token]);

        /*
         | T-263 — a gift to a door is named by the door, not by «الملفات التي
         | اخترتها»: the donor chose «كفالة حلقة قرآن» and chose no file at
         | all. The door's own number goes with it, which is the number the
         | association reads the transfer against.
         |
         | A door names no family, so this adds nothing rule 2 keeps off the
         | page.
         */
        $door = $donation->allocations()
            ->whereNotNull('campaign_id')
            ->with('campaign')
            ->get()
            ->pluck('campaign')
            ->filter(fn (?Campaign $c) => $c?->isDoor())
            ->first();

        return view('public.donation-receipt', [
            'donation' => $donation,
            'door' => $door,
            'qrSvg' => $qr->svg($url, moduleSize: 4, quietZone: 2),
            'legalName' => trim((string) Setting::value(
                'association_legal_name',
                config('sanabel.setting_defaults.association_legal_name')
            )),
            'licenceNo' => trim((string) Setting::value(
                'association_licence_no',
                config('sanabel.setting_defaults.association_licence_no')
            )),
        ]);
    }

    /**
     * T-483 — the listed campaigns whose own number answers a search.
     *
     * @return array<int,int>
     */
    private function campaignsNumbered($listed, string $file): array
    {
        return $listed
            ->whereNotNull('reference_no')
            ->pluck('reference_no', 'id')
            ->filter(fn ($number) => Beneficiary::fileNumberMatches($number, $file))
            ->keys()
            ->all();
    }

    /**
     * T-483 — the published families whose number answers a search, and
     * none at all while the switch keeps the number off the campaign card.
     *
     * @return array<int,int>
     */
    private function familiesNumbered(string $file): array
    {
        $shown = (bool) Setting::value(
            'show_monthly_funding_on_campaign',
            config('sanabel.setting_defaults.show_monthly_funding_on_campaign')
        );

        if (! $shown) {
            return [];
        }

        return Beneficiary::query()
            ->published()
            ->whereNotNull('file_number')
            ->pluck('file_number', 'id')
            ->filter(fn ($number) => Beneficiary::fileNumberMatches($number, $file))
            ->keys()
            ->all();
    }

    /**
     * T-83 — the family's monthly funding to show beside its own campaign,
     * keyed by campaign, and empty when the association has closed the switch.
     *
     * The association asked for the choice on 13 October: a campaign answers a
     * one-off cost, and whether the monthly need goes on the same page beside
     * it is theirs to decide. Masked like every other donor view — rule 2 has
     * no exception for a campaign page.
     *
     * The month is the current one, named explicitly. A campaign is not a
     * month's pledge, so the block says how this month stands and leaves the
     * turn of the month to the family's own page, which is a click away. It is
     * also what keeps the page to one batch of sums instead of walking the
     * open months once per campaign on it.
     *
     * @param  Collection<int,Campaign>  $campaigns
     * @return array<int,array<string,mixed>>
     */
    private function monthlyFunding($campaigns): array
    {
        $on = (bool) Setting::value(
            'show_monthly_funding_on_campaign',
            config('sanabel.setting_defaults.show_monthly_funding_on_campaign')
        );

        if (! $on) {
            return [];
        }

        $withFamily = $campaigns->filter(fn (Campaign $campaign) => $campaign->beneficiary !== null);

        if ($withFamily->isEmpty()) {
            return [];
        }

        // Everything the card reads, loaded for the whole page at once.
        $families = $withFamily->map(fn (Campaign $campaign) => $campaign->beneficiary);
        $families->load(['assessments.overrides', 'region', 'members', 'housing', 'healthRecords', 'basketItems.basket']);

        $month = $this->coverage->currentMonth();
        $funded = $this->coverage->fundedForMonthForMany($families, $month);

        return $withFamily
            ->mapWithKeys(fn (Campaign $campaign) => [
                $campaign->getKey() => (new MaskedCaseResource(
                    $campaign->beneficiary,
                    $funded[$campaign->beneficiary->getKey()] ?? 0,
                    $month,
                ))->resolve(),
            ])
            ->all();
    }
}
