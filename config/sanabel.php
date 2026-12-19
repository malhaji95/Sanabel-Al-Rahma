<?php

return [
    // One base currency. USD exists only as a reference rate for reading approval thresholds.
    'currency' => env('SANABEL_CURRENCY', 'SYP'),

    /*
     | T-498 — the channel whose fee rule («رسوم القنوات») the donation forms
     | read when a donor covers the fees, until the settings screen names
     | another. Every transfer lands in the one شام كاش wallet (TransferRouting).
     */
    'donation_fee_channel' => 'sham_cash',

    /*
     | T-498 — the most one donation may be, on every form a donor or the desk
     | types an amount on. Far above any real gift, and low enough that the
     | donation, the fees covered and the share added together can never
     | outgrow a 64-bit integer, which is what a total that turned into a
     | float would do to the receipt and the donations screen.
     */
    'donation_amount_max' => 1_000_000_000_000,

    /*
     | T-91 — whether a search engine may index this deployment.
     |
     | A demo carries generated families under the association's name, and a
     | search result showing one is the association's name beside test data.
     | So it follows the demo seed: a container seeded with synthetic families
     | says noindex, and the association's real deployment — DEMO_SEED=false —
     | is found like any other site. Set it explicitly to override either way.
     */
    'allow_indexing' => env('SANABEL_ALLOW_INDEXING', ! env('DEMO_SEED', false)),

    /*
     | T-97 — whether this deployment is a demonstration: synthetic families
     | are allowed to exist, and `demo:reset` is allowed to empty the database
     | and build it again. A real deployment never sets it, and the command
     | refuses outright without it.
     */
    'demo_seed' => (bool) env('DEMO_SEED', false),

    /*
     | T-179 — whether the second factor is enforced on the panels.
     |
     | «اعمل إيقاف للتحقق بخطوتين بشكل مؤقت», 28 October. T-38 put a TOTP gate
     | in front of every panel screen for the four roles that hold the whole
     | system — admin, council, and the two board directors — and there was no
     | way to lift it for an afternoon of training without editing the code.
     |
     | Enforced unless this says otherwise, and it is read from the server's
     | environment rather than from the settings screen on purpose: an account
     | that got into the panel must not be able to turn off the lock on the
     | panel. Lifting it needs a hand on the server and a restart, which is
     | also what makes putting it back a deliberate act.
     |
     | While it is off, every panel screen carries a red band saying so. That
     | band is the whole safety of the thing: «مؤقت» is a promise somebody has
     | to keep, and a switch nobody can see is a switch nobody remembers.
     |
     | What it does NOT do: it does not unenrol anybody, does not delete a
     | secret, and does not change which roles are meant to carry one. The
     | enrolment page stays open throughout, and putting the switch back shuts
     | the gate again on the next request.
     */
    'two_factor_enforced' => filter_var(
        env('SANABEL_TWO_FACTOR', true),
        FILTER_VALIDATE_BOOL,
    ),

    /*
     | T-339 — the country a telephone number belongs to when nobody said.
     |
     | A donor typing 0931234567 means Syria, because that is where the
     | association works; the same ten digits typed by somebody in Amman mean
     | Jordan, and the picker beside the field is how they say so. This is the
     | assumption made only when the number carries no code of its own.
     |
     | Data, not code (rule 5): the association moving, or adding a second
     | country, is a line in `.env`.
     */
    'default_dial' => env('SANABEL_DEFAULT_DIAL', '963'),

    /*
     | T-347 — what a telephone in the field may hold, and for how long.
     |
     | Twenty-five unsent families is the design figure and twenty is where the
     | application says «send what you have»: the browser's own store is small
     | and shared, and one family with twenty photographs fills it for every
     | other family on the device.
     |
     | Seven days is how long an unsent file may sit before the device forgets
     | it. A telephone carrying a family's name, national number and address is
     | an archive in somebody's pocket, and a lost telephone is the reason this
     | number exists at all.
     */
    'field' => [
        'unsent_families' => env('SANABEL_FIELD_UNSENT', 25),
        'warn_at' => env('SANABEL_FIELD_WARN_AT', 20),
        'keep_unsent_days' => env('SANABEL_FIELD_KEEP_DAYS', 7),

        /*
         | T-354 — what a telephone may carry home besides the answers.
         |
         | Six papers to a family and two megabytes each: a delegate
         | photographs an identity card, a lease, a medical report and the
         | room itself, and a browser's own store is small and shared with
         | every other site on the device. The server holds the same two
         | numbers because the device is not trusted to: a rooted telephone
         | can be told any limit at all.
         |
         | They used to wait for a wireless network by default, because a day
         | of visits was a dozen megabytes and that is the delegate's own
         | money. Both halves of that reason have gone (T-410, below).
         */
        'attachments_per_family' => (int) env('SANABEL_FIELD_ATTACHMENTS', 6),

        /*
         | T-400 — «لازم ترفع الحجم المسموح لأنه المندوب غير ممكن يضغط الصور
         | عنده عالموبايل», ١١ ديسمبر.
         |
         | وهو محقّ: كانَ السقفُ ميغابايتين, وصورةُ جوالٍ حديثٍ بينَ ثلاثةٍ
         | وثمانية. فأغلبُ الأوراقِ كانتْ تُرَدُّ في البيتِ برسالةٍ تطلبُ من
         | المندوبِ أن يُصوّرَ بدقّةٍ أقلّ — وهذا ما لا يفعلُه أحدٌ واقفٌ في
         | بيتِ أسرة.
         |
         | فالسقفُ ستّةٌ الآن, ولا تبلغُها ورقةٌ عملياً: الجهازُ يُصغّرُ الصورةَ
         | قبلَ حفظِها بلا أن يُطلَبَ من المندوبِ شيء, فتصيرُ نحوَ ثلاثِ مئةِ
         | كيلوبايت. والسقفُ حارسٌ لمن لا يقدرُ متصفّحُه على التصغير (صيغةُ
         | آيفون HEIC مثلاً), ويبقى دونَ سقفِ المكتبِ كما كان.
         */
        'attachment_max_bytes' => (int) env('SANABEL_FIELD_ATTACHMENT_MAX_BYTES', 6 * 1024 * 1024),

        /*
         | طولُ الضلعِ الأكبرِ بعدَ التصغير, وجودةُ الحفظ. ١٦٠٠ بكسل بجودةِ
         | ٧٢٪ تُعطي نحوَ ثلاثِ مئةِ كيلوبايت تُقرأُ فيها الهويةُ وعقدُ
         | الإيجارِ بوضوح — أصغرُ عشرَ مرّاتٍ من الأصل, وهو ما تحتاجُه شبكةٌ
         | ضعيفةٌ أكثرَ ممّا تحتاجُ دقّةً لا ينظرُ إليها أحد.
         */
        'attachment_long_edge' => (int) env('SANABEL_FIELD_ATTACHMENT_EDGE', 1600),
        'attachment_quality' => (float) env('SANABEL_FIELD_ATTACHMENT_QUALITY', 0.72),
        /*
         | T-410 — papers go out on whatever network there is.
         |
         | Two things were wrong with waiting for a wireless one, and the
         | second is the serious one.
         |
         |   The price has gone. T-400 shrinks every paper on the device to
         |   about three hundred kilobytes, so a full day of visits is some
         |   two megabytes rather than a dozen. The bundle this was protecting
         |   is no longer being spent.
         |
         |   And the gate never worked on half the telephones. `onWifi()` asks
         |   `navigator.connection`, which Safari on iPhone and Firefox do not
         |   implement at all — so it answers «not on wi-fi» on those devices
         |   for ever, wi-fi included. On an iPhone the papers were therefore
         |   never sent automatically on any network: they sat in the queue
         |   until the delegate pressed «أرسل الأوراق الآن», and if nobody
         |   pressed it they were forgotten after `keep_unsent_days`. That is
         |   part of «الموضوع عم يسبب إلنا مشاكل كبيرة بالعمل الميداني».
         |
         | The switch stays, and an association on metered connections can
         | close it again from `.env`. What changes is which way it points
         | when nobody has said.
         */
        'attachments_wifi_only' => (bool) env('SANABEL_FIELD_ATTACHMENTS_WIFI_ONLY', false),
    ],

    /*
     | T-87 — how long a page of the donor's list of families is held before it
     | is computed again.
     |
     | The figures on it move when money is verified, which is done by hand
     | here, so a minute is nothing anybody reads against a clock. A setting the
     | association changes does not wait for it: the cache key carries a token
     | that changes with the settings table.
     |
     | Set it to 0 to compute every request, which is what the test suite does.
     */
    'public_list_cache_seconds' => env('SANABEL_PUBLIC_LIST_CACHE', 60),

    /*
     | How a date is written out.
     |
     | The interface language is Arabic (APP_LOCALE=ar), but Carbon's plain
     | `ar` writes the months as «أكتوبر» and Syria writes «تشرين الأول».
     | Only the month names differ between the two; the weekdays are identical.
     | T-83 put a month on the donor's card, so this stopped being cosmetic.
     */
    'date_locale' => env('SANABEL_DATE_LOCALE', 'ar_SY'),

    /*
     | Where media is stored. Never a public URL either way.
     |
     |   media_local — private local disk, signed expiring URLs (the default)
     |   media       — S3-compatible private bucket (preferred once available)
     */
    'media_disk' => env('SANABEL_MEDIA_DISK', 'media_local'),

    /*
     | T-58 — FILE-01. What may be uploaded at all, and how an upload is held.
     |
     | The stored extension is taken from the key of this map, never from the
     | name the browser sent: a file called paper.php that sniffs as a JPEG is
     | stored as a JPEG, and one that sniffs as anything not listed here is
     | refused outright. HEIC is on the list because a delegate photographs a
     | document on an iPhone.
     */
    'media' => [
        'max_bytes' => (int) env('SANABEL_MEDIA_MAX_BYTES', 8 * 1024 * 1024),

        /*
         | T-275 — what an artwork upload on the PUBLIC disk may be.
         |
         | The six artwork fields (a banner, a home card, a gift design, a
         | news picture, a campaign picture, a page section) carried
         | Filament's `->image()` and nothing else, and `->image()` is
         | `image/*` — which includes `image/svg+xml`. An SVG is a document
         | that may carry script, these land on the public disk, and the
         | public disk is served from the site's own origin, where the
         | content policy allows inline script from 'self'. So a content
         | account could put a running script at an address on our domain.
         |
         | Three raster types, named one by one. The private disk's list
         | below is the other one, and it is longer because a family's
         | papers include a PDF and a telephone photograph.
         */
        'artwork_types' => ['image/jpeg', 'image/png', 'image/webp'],

        /*
         | T-413 — «عندنا مشكله مانقدر نرفع صور للحملات», 13 December, over a
         | screenshot of the campaign form stuck on «جاري رفع الملف...».
         |
         | A picture is shrunk in the browser before it leaves the telephone:
         | its long edge brought down to this many pixels, never up. A phone
         | photograph is three to eight megabytes; at that edge an ordinary
         | photograph is well under one (measured: a 5.5 MB 4000x3000 file
         | arrived at 1920x1440; random noise, the worst case for JPEG, still
         | came to 1.7 MB). 1920 is the widest artwork the site draws (the
         | hero), so nothing on the page loses sharpness.
         |
         | The ceiling is on the ORIGINAL file the phone hands over, before it
         | is shrunk. It was 4 MB, which turned away an ordinary phone
         | photograph before it was ever shrunk. It sits 2 MB under Livewire's
         | own temporary-upload ceiling (12 MB) on purpose: the browser
         | re-encodes a PNG even when it need not shrink it, and that can make
         | the file larger (measured: 10.56 MB in, 12.10 MB out), so a PNG just
         | under a 12 MB ceiling would pass the browser and be refused by the
         | server. Ten leaves room for that growth.
         */
        'artwork_long_edge' => (int) env('SANABEL_ARTWORK_LONG_EDGE', 1920),
        'artwork_max_kb' => (int) env('SANABEL_ARTWORK_MAX_KB', 10240),

        /*
         | T-413 — how long a panel upload may run before the screen says so.
         |
         | Livewire's upload request has no timeout of its own, so a stalled
         | 4G link leaves «جاري رفع الملف...» on the button for ever with no
         | message at all — the screenshot. After this many seconds the panel
         | tells the user, in Arabic, what to do. It claims nothing it cannot
         | know: a slow upload that is still moving is told to wait.
         */
        'upload_watchdog_seconds' => (int) env('SANABEL_UPLOAD_WATCHDOG_SECONDS', 60),

        'allowed' => [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            'application/pdf' => 'pdf',
        ],

        /*
         | FILE-02 asks for an antivirus scan, and no scanner is wired to this
         | system: that needs a service the association has to provide. Turning
         | this on makes every new upload land as `pending` and withholds it
         | until something marks it clean, so the gate is ready the day they
         | have one. Off, an upload that passes the checks above is served.
         */
        'require_external_scan' => env('SANABEL_MEDIA_REQUIRE_SCAN', false),
    ],

    /*
     | The relation values that count as an orphan for the V factor. A domain
     | value, so it is data rather than a literal buried in the score service.
     */
    'orphan_relation_keys' => ['orphan', 'يتيم'],

    /*
     | T-56 — the response headers a browser needs in order to defend the page
     | (APP-06 of the security roadmap). Data, not code, so a directive is
     | tightened without a deploy.
     */
    'security' => [
        'headers' => [
            // Never guess a type: an uploaded file that sniffs as script is
            // the classic way a private bucket becomes an XSS vector.
            'X-Content-Type-Options' => 'nosniff',
            // frame-ancestors below says the same thing to a modern browser;
            // this is for the ones that do not read it.
            'X-Frame-Options' => 'DENY',
            // A file number must not travel to another site in a Referer.
            'Referrer-Policy' => env('SANABEL_REFERRER_POLICY', 'no-referrer'),
            // The field app needs the delegate's position for the survey's GPS
            // question. Nothing here uses a camera, a microphone or payment.
            'Permissions-Policy' => env(
                'SANABEL_PERMISSIONS_POLICY',
                'geolocation=(self), camera=(), microphone=(), payment=(), usb=()',
            ),
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'X-Permitted-Cross-Domain-Policies' => 'none',
        ],

        'csp' => [
            'enabled' => env('SANABEL_CSP_ENABLED', true),
            // Turn this on to watch what a tightened policy would break before
            // it breaks it.
            'report_only' => env('SANABEL_CSP_REPORT_ONLY', false),
            'directives' => [
                'default-src' => ["'self'"],
                // Livewire injects inline script and Alpine compiles with
                // `new Function`. Both have to stay until the front end is
                // built with nonces; no other origin may load script either
                // way, which is where most of the value is.
                'script-src' => ["'self'", "'unsafe-inline'", "'unsafe-eval'"],
                'style-src' => ["'self'", "'unsafe-inline'"],
                // The typeface is self-hosted; nothing is fetched from a CDN.
                'font-src' => ["'self'", 'data:'],
                'img-src' => ["'self'", 'data:', 'blob:'],
                'connect-src' => ["'self'"],
                'media-src' => ["'self'"],
                // The delegate field app registers a service worker.
                'worker-src' => ["'self'", 'blob:'],
                'manifest-src' => ["'self'"],
                'object-src' => ["'none'"],
                'base-uri' => ["'self'"],
                // A login form cannot be pointed at somebody else's server.
                'form-action' => ["'self'"],
                'frame-ancestors' => ["'none'"],
                'upgrade-insecure-requests' => [],
            ],
        ],

        /*
         | T-57 — APP-04 and IAM-03. Requests a minute, per signed-in account
         | and per address for anyone not signed in. Numbers, so the
         | association raises one without a deploy if a delegate on a bad line
         | keeps hitting it.
         */
        'rate_limits' => [
            // The public login form had no limit at all; the panels' own login
            // carries Filament's five a minute.
            'login' => env('SANABEL_RATE_LOGIN', 5),
            'login_per_hour' => env('SANABEL_RATE_LOGIN_HOUR', 20),
            // T-337 — the donor's own registration form, which writes rows.
            'register' => env('SANABEL_RATE_REGISTER', 5),
            'register_per_hour' => env('SANABEL_RATE_REGISTER_HOUR', 20),
            // T-442 — the family's activation link, per address, on top of
            // the wrong tries each link allows.
            'activation' => env('SANABEL_RATE_ACTIVATION', 10),
            'activation_per_hour' => env('SANABEL_RATE_ACTIVATION_HOUR', 30),
            // T-487 — the volunteer's phone code, per account and per address, an hour.
            'volunteer_code_per_hour' => env('SANABEL_RATE_VOLUNTEER_CODE_HOUR', 3),
            'volunteer_code_ip_per_hour' => env('SANABEL_RATE_VOLUNTEER_CODE_IP_HOUR', 10),
            // Reads: a donor paging a list, a delegate opening files.
            'api' => env('SANABEL_RATE_API', 90),
            // Writes: a basket hold, a declared transfer, an approval.
            'api_write' => env('SANABEL_RATE_API_WRITE', 30),
            // A field app coming back online pushes its queued visits in a
            // burst, so this one is deliberately looser than the other writes.
            'sync' => env('SANABEL_RATE_SYNC', 60),
            // The one route that takes a national ID (T-38).
            'national_id' => env('SANABEL_RATE_NATIONAL_ID', 10),
            /*
             | T-385 — بابُ إشعارِ شام كاش. فضفاضٌ عن قصد: من يطرُقُه خادمُهم
             | لا متصفّح، وردُّ 429 على إشعارِ دفعٍ حقيقيٍّ أسوأُ بكثيرٍ من
             | طلبٍ زائدٍ يُفَكُّ ختمُه ثمَّ يُرفَض. والحدُّ هنا حارسُ ضجيجٍ
             | لا حارسُ هويّة؛ الهويّةُ هي الختم.
             */
            'shamcash_callback' => env('SANABEL_RATE_SHAMCASH', 300),
            /*
             | T-66 — /livewire/update, which T-57 missed because its test only
             | looked at the api/ prefix. It is the write path for the donor
             | portal, the family portal and every panel screen, and the public
             | case list reaches it without signing in at all.
             |
             | Generous on purpose: a live form sends a request per field, and a
             | clerk working through a long family file legitimately makes
             | hundreds in a few minutes. The point is to stop a script, not to
             | slow the office down.
             */
            'livewire' => env('SANABEL_RATE_LIVEWIRE', 300),
        ],

        /*
         | T-84 — APP-07. What a browser, a proxy or a CDN may keep a copy of.
         |
         | Laravel's own default on a page that has a session is
         | «no-cache, private». That stops a shared cache holding it and makes
         | the browser revalidate — but it still lets the browser *store* it.
         | On a shared office machine, or a delegate's phone handed to someone
         | else, the back button after signing out then redraws a family file
         | from disk. `no-store` is the difference, and it is what the
         | association's own file asks for.
         |
         | The rule is not a list of personal pages, because a list is how a
         | page gets missed: every response to a signed-in request is
         | no-store, whatever route it came from. `paths` is only for what can
         | be reached *without* signing in and must still never be kept — the
         | signed media route above all, whose URL is short-lived precisely
         | because the file behind it is a family's paper.
         |
         | Deliberately not here: the public pages. A guest reading the news or
         | the masked case list is reading what everyone reads, and making a
         | CDN forget it between visitors buys nothing.
         */
        'no_store' => [
            // Every signed-in response, on any route.
            'authenticated' => env('SANABEL_NO_STORE_AUTHENTICATED', true),
            'paths' => [
                // The signed media route: a family's documents (FILE-03).
                'storage/*',
                // Livewire's own write and upload endpoints. The asset routes
                // under livewire/ are deliberately left out — livewire.js is a
                // static file, and no-store on it means a fresh download on
                // every page.
                'livewire/update',
                'livewire/upload-file',
                'livewire/preview-file/*',
                // Every API response. Behind auth:sanctum today, so this is
                // the belt to that braces.
                'api/*',
                // A login form carries a CSRF token tied to one session.
                'login',
                'register',
                'admin/login',
                'association/login',
                'provider/login',
                // T-442 — the family's activation link: the token is in the
                // address, and the page is answered on every door of it.
                'activate/*',
            ],
        ],

        'hsts' => [
            'enabled' => env('SANABEL_HSTS_ENABLED', true),
            'max_age' => env('SANABEL_HSTS_MAX_AGE', 31536000),
            'include_subdomains' => env('SANABEL_HSTS_SUBDOMAINS', true),
            // Submitted once and painful to undo, so it is their call on their
            // own domain.
            'preload' => env('SANABEL_HSTS_PRELOAD', false),
        ],
    ],

    /*
     | Defaults used only when the matching row is missing from the `settings` table.
     | Everything operational lives in `settings` so it changes without a deploy.
     */
    /*
     | T-81 — the privacy policy in force. The text lives in
     | database/data/policies/privacy-<version>.md, and this names which version
     | a family is agreeing to. They move together: a new version is a new file
     | and a changed number, so «which text did this family agree to» always has
     | an answer, and a typo fixed in the CMS does not become a new version.
     |
     | T-116 — 1.1 is 1.0 with the association's new name and nothing else.
     | The rename is still a new version rather than an edit of 1.0, because
     | the families who consented agreed to that text as it stood, and the
     | file they agreed to has to stay on disk to say so.
     */
    'privacy_policy' => [
        'version' => '1.1',
        'adopted_on' => '2026-10-21',
        // Their legal adviser may revise it; until then this is what is in force.
        'pending_legal_review' => true,
    ],

    /*
     | T-228 — «في صفحة الكفالات لازم يظهر كل كفاله، ايش نوعها يتيم ارمله
     | طالب», 1 November. Which of the association's classifications is a
     | sponsorship door, in their own words.
     |
     | Data rather than code (§5): the eight classifications on a file mix
     | the sponsorship kinds with the zakat categories — فقير and مسكين and
     | غارم are grounds for a payment, not kinds of sponsorship — so the
     | three they named are the doors, and adding a fourth is one line here
     | rather than a change to any query.
     |
     | A door is still only drawn when a published file carries it, so this
     | list widens nothing on its own.
     */
    'sponsorship_kinds' => ['orphan', 'widowed', 'student'],

    /*
     | T-242 — the country key the gift page offers first. Syria, because
     | that is where the association and most of its donors' families are;
     | the field is typed over for anybody else.
     */
    'gift_default_country_code' => '+963',

    /*
     | T-462 — where the recipient's name is written on a design, in the
     | design's own 1200 × 675 pixels: the middle of the blank, its width,
     | and the largest letter that fits it. A longer name is drawn smaller.
     |
     |   box  — «إلى الغالي: ____», the box beside the phrase.
     |   line — «إلى روح …:» over a line across the card, the name under it.
     */
    'gift_name_slots' => [
        'box' => ['x' => 772, 'y' => 196, 'width' => 270, 'size' => 30],
        'line' => ['x' => 778, 'y' => 300, 'width' => 470, 'size' => 30],
    ],

    /*
     | T-355 — أعلام الميزات: الأبواب التي تُغلَق بلا نشر كود.
     |
     | The association asked for these as an operational function, and the
     | operational meaning is one thing: close a whole path on a Friday
     | afternoon without waiting for a release. Hiding its heading is not
     | that — a link to «الهدايا» lives in a hundred WhatsApp messages, and
     | a door that is shut has to be shut for whoever pushes it.
     |
     | So a flag does two things at once. It closes the routes it owns, and
     | every row of content pointing into them stops being drawn: the bar,
     | the footer, the tiles, the cards. One rule, so a heading cannot
     | outlive the page it leads to.
     |
     | The default is what a fresh install ships with. The switch itself is a
     | settings row, which means it is audited by rule 4 — who moved it and
     | when — and changeable from the panel like every other decision the
     | association owns.
     */
    'features' => [
        'gift' => ['default' => true, 'paths' => ['gift']],
        /*
         | T-478 — «أطلق فزعتك» is a page of its own at /launch-campaign, and
         | it is the campaigns door's: closing فزعة closes it with the rest.
         */
        'campaigns' => ['default' => true, 'paths' => ['campaigns', 'launch-campaign']],
        'sponsorships' => ['default' => true, 'paths' => ['sponsorships']],
        'general_donation' => ['default' => true, 'paths' => ['donate']],
        /*
         | T-337 built the donor's own account. Closing it leaves signing in
         | open, which is the point: a door that stops taking new people is
         | not a door that locks the ones already inside.
         */
        'donor_registration' => ['default' => true, 'paths' => ['register']],

        /*
         | T-383 — الدفعُ عبرَ شام كاش. مغلقٌ افتراضياً، وهو الوحيدُ كذلك بينَ
         | البوابات: الجمعيةُ تفتحُه حينَ ترى الربطَ يعملُ بعينَيها، لا حينَ
         | نرفعُ نحنُ الشيفرة.
         |
         | ويملكُ المقطعَ الأولَ «pay» وحدَه. إشعارُ شام كاش يصلُ على
         | «/shamcash/callback» خارجَ هذا المقطعِ عن قصد: إغلاقُ بابٍ أمامَ
         | متبرعٍ جديدٍ شيء، وقطعُ خبرِ فاتورةٍ خرجتْ قبلَ الإغلاقِ شيءٌ آخر.
         */
        'shamcash' => ['default' => false, 'paths' => ['pay']],

        /*
         | T-487 — المسار التطوعي. مغلقٌ افتراضياً: صفحتُه التعريفية «قيد
         | التجهيز» (T-478)، والجمعيةُ تفتحُه حينَ تُطلقُ المسار وتوجّه زرَّ تلك
         | الصفحة إلى /volunteers/join. يملكُ المقطعَ «volunteers» وحدَه؛
         | المقطعُ «volunteer» للصفحة التعريفية لا له.
         */
        'volunteering' => ['default' => false, 'paths' => ['volunteers']],
    ],

    'setting_defaults' => [
        /*
         | T-95 — OPS-03. Who hears a security alert: the roles the association
         | names. Empty until they do, and nothing is sent while it is empty —
         | an alert addressed to nobody is worse than none, because it reads
         | like a control that exists.
         */
        'security_alert_roles' => [],

        /*
         | T-356 — who may break the glass, and for how long at most.
         |
         | Empty until the association names the roles, and while it is empty
         | nobody can open a grant at all. That is the same answer
         | `security_alert_roles` gives above, and for the same reason: an
         | authority nobody was named for is not an authority, it is a door
         | with no lock. We do not get to decide who in the association may
         | widen somebody's permissions for an afternoon.
         |
         | Four hours is a starting ceiling and theirs to change. It is the
         | longest a grant may be written for, not how long one lasts: each
         | says its own end.
         */
        /*
         | T-359 — ت-٥: the figure above which one signature is not an
         | approval. In the smallest unit of the currency, like every other
         | sum in this system (rule 9).
         |
         | Zero means no ceiling, and zero is the default: we do not get to
         | decide what counts as a large transfer for this association. Until
         | they set it, the path behaves exactly as it did.
         */
        'approval_ceiling' => 0,

        'break_glass_roles' => [],
        'break_glass_max_hours' => 4,
        /*
         | T-423 — days an ended exception may wait for its review before the
         | security desk is told. Seven is a starting value; the association
         | changes it on the settings screen.
         */
        'exception_review_days' => 7,
        /*
         | T-466 — «موافقون على مدة 30 يوماً كحد أقصى للاستثناء», 15 December.
         | The longest term a conflict-of-interest waiver may be granted for,
         | counting the day it is granted. The settings screen takes 1 to 30.
         */
        'conflict_waiver_max_days' => 30,

        /*
         | T-434 — «يرد مبلغ الخطأ. او عند الغاء ... ويبقى بالصندوق العام ألا
         | اذا طلب المتبرع رده.» Days the donor has to ask for the unspent part
         | back: from the day the money was confirmed for a wrong amount or a
         | cancelled donation, from the day the campaign was cancelled for a
         | cancelled campaign. Thirty was proposed and not objected to; the
         | association changes it on the settings screen.
         */
        'refund_request_days' => 30,

        /*
         | T-485 — سفير سنابل الوفاء, the points (V4.1 §09, §12 «القيم تحتاج
         | محاكاة واعتمادًا»). Every number is the document's own and a row
         | here, so the association moves it on the settings screen; a point
         | already written keeps the rule it was worked out under.
         |
         |   P = min(cap, per_unit × min(n, full_rate_units) + max(0, n − full_rate_units)),
         |   n = floor(A / unit), for each donor, ambassador and month.
         |
         | And the answers of 15 December: points settle thirty days after the
         | donor's first confirmed donation (2), an instalment counts for
         | twelve months (3), a link is valid for thirty days (4).
         */
        'ambassador_unit' => 1000,
        'ambassador_points_per_unit' => 10,
        'ambassador_full_rate_units' => 30,
        'ambassador_monthly_cap' => 600,
        'ambassador_reach_points' => 10,
        'ambassador_reach_threshold' => 1000,
        'ambassador_new_points' => 20,
        'ambassador_new_threshold' => 1000,
        'ambassador_new_window_days' => 30,
        'ambassador_settle_days' => 30,
        'ambassador_referral_days' => 30,
        'ambassador_instalment_months' => 12,

        /*
         | T-486 — §11 «كل 100 نقطة مؤكدة = سنبلة كاملة … فضي 500، ذهبي 1,000،
         | بلاتيني 2,000 نقطة», and §14 «الاعتراض خلال 30 يومًا، رد مستهدف 10
         | أيام عمل». The objection's ten working days are the complaints
         | desk's own clock, under the category «نقاط السفير».
         */
        'ambassador_sunbula_points' => 100,
        'ambassador_level_silver' => 500,
        'ambassador_level_gold' => 1000,
        'ambassador_level_platinum' => 2000,
        'ambassador_objection_days' => 30,
        'complaint_due_working_days_ambassador_points' => 10,

        /*
         | T-488 — §12, the annual index out of 100:
         | 35 × min(1, annual financial ÷ 3,000) + 35 × min(1, new ÷ 50)
         | + 20 × qualifying months ÷ 12 + 10 × min(1, returning ÷ 20).
         | A qualifying month is one with at least one donor at 1,000 net.
         | «القيم تحتاج محاكاة واعتمادًا» — every figure is a row.
         */
        'ambassador_index_weight_financial' => 35,
        'ambassador_index_financial_target' => 3000,
        'ambassador_index_weight_new' => 35,
        'ambassador_index_new_target' => 50,
        'ambassador_index_weight_months' => 20,
        'ambassador_index_months_target' => 12,
        'ambassador_index_weight_returning' => 10,
        'ambassador_index_returning_target' => 20,
        'ambassador_qualifying_threshold' => 1000,

        /*
         | T-442 — «الرابط بيضل صالح 7 ايام» (item 13). And the wrong tries a
         | link takes before it closes: four digits are ten thousand guesses,
         | so five is a starting value the association may lower or raise.
         */
        'family_activation_days' => 7,
        'family_activation_max_attempts' => 5,

        /*
         | T-239 — «نحتاج قائمة أسباب منظمة» for reopening a file, 3 November.
         |
         | Their words, not ours, and a setting rather than a constant: the
         | list is edited on the settings screen without a deploy, and a
         | reason that is not on it is refused, so the record stays
         | countable. These five are a starting list drawn from the endings
         | the system actually has — the association rewrites them.
         */
        /*
         | T-240 — «نعتمد مدة يومين عمل بدل 3 أيام، مع إمكانية تعديل عدد
         | الأيام من لوحة الإعدادات دون الرجوع للمبرمج», 3 November.
         |
         | Two working days, and who hears about it: the desk that holds the
         | task, and the desk above it. Roles rather than names, so «مدير
         | عمليات» the day they create one is a line on a screen. And the
         | association's own week, because Friday and Saturday are an
         | assumption of ours until they say otherwise.
         */
        'data_task_due_working_days' => 2,
        'data_task_alert_roles' => ['data_supervisor'],
        'data_task_escalation_roles' => ['executive_director', 'deputy_executive_director'],
        /*
         | T-320 — «مهلة تصعيد» for a complaint, phase two, item 3.
         |
         | Three working days rather than the data desk's two: a complaint is
         | read, asked about and answered, where a change request is read and
         | decided. The association moves both from the settings screen.
         |
         | The escalation list is the one they already named for an overdue
         | task. Nothing here invents a second chain of command.
         */
        'complaint_due_working_days' => 3,
        /*
         | T-427 — «Triage»: the window follows the priority the desk set. A
         | normal ticket keeps the three days above; these two are the urgent
         | and the low, and the association moves them on the same screen.
         */
        'complaint_due_working_days_urgent' => 1,
        'complaint_due_working_days_low' => 5,
        'complaint_escalation_roles' => ['executive_director', 'deputy_executive_director'],
        'weekend_days' => ['friday', 'saturday'],

        /*
         | T-241 — «اختيار مبلغ جاهز أو إدخال مبلغ مخصص». The ready amounts
         | are the association's own; the custom amount is whatever the donor
         | types, so this list narrows nothing.
         |
         | T-379 — «بالهدايا العملة القديمة لازم الجديدة والمبالغ 500 1000
         | 2500 5000», 7 December. They were right and the fault was ours:
         | T-136 put «ليرة سورية جديدة» beside every figure on the site, and
         | these four stayed at the magnitudes of the old lira — fifty
         | thousand, a hundred, two hundred and fifty, five hundred. A page
         | that writes the new currency's name over the old currency's numbers
         | asks a donor to give a hundred times what they meant.
         |
         | Divided by the hundred that separates the two, which is what they
         | wrote: 500, 1,000, 2,500, 5,000.
         |
         | The value is read through `Setting::value()` so it can be moved
         | without a release — but there is no screen for it yet, so today it
         | moves here. That screen is worth building when they next want these
         | changed.
         */
        'gift_amounts' => [500, 1000, 2500, 5000],

        /*
         | T-498 — «تحمّل أجور الدفع والتحويل» and «سهم في استدامة الخير»,
         | 19 December. Two switches, each off until the association turns it
         | on; the suggested shares in the new lira, beside the gift amounts
         | above and below them, and theirs to rewrite; and whether a donor may
         | type a share of their own («أو مبلغ يحدده المتبرع بنفسه»).
         */
        'donation_fee_cover_enabled' => false,
        'donation_sustain_enabled' => false,
        'donation_sustain_free_amount' => true,
        'donation_sustain_amounts' => [250, 500, 1000],
        // The most a share the donor types may be; theirs to change.
        'donation_sustain_max' => 10_000_000,

        /*
         | T-249 — «نقترح يكون استقرار الدخل مثبت لمدة ثلاثة أشهر على الأقل،
         | وتكون المدة قابلة للتعديل من الإعدادات», 4 November. Their own
         | number, and their own request that it be movable.
         */
        'graduation_stable_months' => 3,

        /*
         | T-251 — «نضع اسم المؤسسة وشعارها المعتمد، ورقم الترخيص الصحيح بعد
         | التحقق منه، ورابط الموقع الرسمي عند اعتماده», 4 November.
         |
         | T-254 — and the licence arrived the same day: the Ministry of
         | Social Affairs and Labour's own decision of 30 October 2026,
         | «قرار رقم ت ر/ق/3100», declaring مؤسسة سنابل الوفاء الخيرية in
         | Daraa. So the number is no longer a blank waiting to be checked;
         | it is on a signed decision we have read.
         |
         | The address is still blank, and a field that is empty is simply
         | not drawn — on the gift card and anywhere else that prints it.
         */
        /*
         | T-255 — the name on the decision, printed with the number it was
         | granted under. The brand name «سنابل الوفاء» stays where the
         | identity belongs; this is the legal one, and the two sit in
         | different places on the card for that reason.
         */
        /*
         | T-408 — on 12 December they sent the footer text they want, and it
         | spelt the number «(3100/ت/ر/ق)», the parts in the other order. The
         | number stayed as T-254 had read it, because a message typed at
         | midnight was weaker evidence than the decision itself.
         |
         | T-439 — that is now settled by the association itself: they
         | approved, word for word, «مؤسسة سنابل الوفاء
         | الخيرية، مرخّصة بموجب قرار الإشهار رقم (3100/ت/ر/ق) بتاريخ
         | 30/10/2026، الصادر عن وزارة الشؤون الاجتماعية والعمل في الجمهورية
         | العربية السورية.» So the number is spelt their way, on the footer,
         | the gift card and the receipt alike, and the decision's date is a
         | row of its own beside it. A database that still holds the old
         | spelling is moved by the migration of 14 December; one where the
         | association already typed something else is left as they typed it.
         |
         | The sentence that binds the three is `sanabel.public.licence_line`.
         */
        'association_legal_name' => 'مؤسسة سنابل الوفاء الخيرية',
        'association_licence_no' => '3100/ت/ر/ق',
        'association_licence_date' => '30/10/2026',
        'association_website' => '',

        /*
         | T-408 — «نحتاج علامتهم وعند الضغط عليهم يذهب إلى هناك … كذالك أضافة
         | باقي المنصات مشان بس نعمل حساب يتم أضافتهم يكونو جاهزين ضمن النظام
         | من داخل مو خارجي», 12 December.
         |
         | One row per platform the identity has an icon for. Empty means the
         | association has no account there yet, and an empty row draws
         | nothing: a circle leading nowhere is worse than no circle, which is
         | the reason the footer carried none until today. The two they gave
         | are filled; the rest wait here for the day an account exists, and
         | that day is a line typed on the settings screen, not a deployment.
         */
        'social_facebook' => 'https://www.facebook.com/share/1Q88T2Raix/',
        'social_instagram' => 'https://www.instagram.com/sanabelalwafa82',
        'social_x' => '',
        'social_youtube' => '',
        'social_whatsapp' => '',
        'social_snapchat' => '',

        /*
         | T-258 — «يُضاف بعد الاعتماد الرسمي — لن نعرض رقمًا افتراضيًا»,
         | 5 November, about the contact page's own channels. Empty until
         | they adopt each one, and an empty channel is not drawn: a number
         | nobody approved, on a page that invites strangers to call it, is
         | worse than no number.
         */
        'association_email' => '',
        'association_phone' => '',
        'association_social' => '',

        'reopen_reasons' => [
            'عودة الحاجة بعد الإغلاق أو التخرّج',
            'زوال سبب الإيقاف',
            'خطأ في قرار الرفض',
            'ظهور معطيات جديدة على الأسرة',
            'طلب من الأسرة مع مستندات جديدة',
            // T-249 — «أو اذا تم أكتشاف أشياء عن حالة الأسرة تم أخفاءها
            // من قبل أثناء الدراسة الميدانية», 4 November.
            'اكتشاف معلومات أُخفيت أثناء الدراسة الميدانية',
        ],

        /*
         | T-99 — the figures on the home page, one switch each. The
         | association asked on 15 October to be able to turn any of them off:
         | a counter reading zero on a launch day says the wrong thing, and so
         | does a money total before there is money.
         */
        /*
         | T-441 — «مثل الصورة ولكن نحتاج أعتماد أضافية ولكن بدون تفعيلهم»,
         | 13 December. Their mockup's six on; «فزعات مكتملة» and «الأسر
         | المنشورة» kept within reach but off, and the priority bands, which
         | the mockup does not draw, off with them. A database that already
         | holds the old switches is brought to this by the migration
         | 2026_12_14_040000_the_numbers_strip_as_their_mockup_draws_it.
         */
        'stat_donated' => true,
        'stat_disbursed' => true,
        'stat_beneficiaries' => true,
        'stat_donations' => true,
        'stat_campaigns' => true,
        'stat_covered' => true,
        'stat_campaigns_completed' => false,
        'stat_families' => false,
        'stat_bands' => false,

        /*
         | T-431 — the campaigns band on the home page. «أقترح الحركة التلقائية
         | الهادئة كل 5–7 ثوانٍ، مع إمكانية السحب اليدوي، وتوقف الحركة عند
         | التفاعل مع البطاقة، وإمكانية تعطيل الحركة ا…» — their message was
         | cut off there; the switch is read as «من لوحة التحكم». Six seconds
         | out of the box; the settings screen takes three to fifteen.
         */
        'campaigns_autoplay' => true,
        'campaigns_autoplay_seconds' => 6,

        'basket_hold_hours' => 24,
        // How long before a hold runs out the donor hears about it.
        'basket_warn_hours' => 6,
        // How long a household has to say a payment arrived before it goes
        // back to the finance desk. Proposed; the association may change it
        // from the settings screen without a deploy.
        'receipt_confirm_days' => 7,
        // Days before the current month ends when the next month opens for
        // funding, so a family is not left with a gap at the turn of the month.
        'next_month_opens_days_before' => 7,
        'sponsorship_grace_days' => 7,
        'sponsorship_lapse_after_unpaid' => 2,
        'reassessment_days_stable' => 180,
        'reassessment_days_severe' => 90,
        'reassessment_days_emergency' => 30,
        'badge_silver_min' => 3,
        'badge_gold_min' => 10,
        'verification_target_hours' => 48,
        'deprivation_window_days' => 90,
        'assessment_valid_days' => 180,
        // Coverage thresholds behind the priority badge a donor sees. Below the
        // first is the highest priority; at 100% the case is complete. The
        // association moves these from the settings screen.
        'priority_critical_below' => 41,
        'priority_middle_below' => 61,
        /*
         | T-316 — «مُهَل الاستجابة», البند الثاني من المرحلة الثانية.
         |
         | The two lines the association drew on 26 October were constants in
         | the page that draws them. A reference amount is data (§5), and
         | these are the amounts by which the association judges its own
         | desks: it has to be able to move them without us.
         */
        'follow_up_late_hours' => 24,
        'follow_up_very_late_hours' => 48,
        'referral_validity_days' => 30,
        // Where a donor sends the money when neither the family nor its
        // association says otherwise: direct|association|both.
        'default_transfer_mode' => 'association',
        // How long a closed file keeps its personal data before it may be
        // anonymised. The association settled on five years on 12 Oct 2026,
        // reading it off the Saudi commercial-register period for an
        // establishment, and asked whether it could be moved later: it is a
        // setting, so it moves from the settings screen without a deploy.
        // The period runs from the file's last activity, not from its
        // creation, so a family still being helped is never due.
        'anonymise_after_years' => 5,
        // Whether the system administrator may take part in anonymising a
        // family. Closed by default and opened from the settings screen when
        // the association needs it (13 Oct 2026). Opening it is a change to a
        // setting, so it carries a name and a time.
        /*
         | T-321 — «قواعد مخاطر قابلة للضبط», phase two, item 13.
         |
         | The two checks of docs/07-decisions.md, as switches rather than as
         | code. Both start on, which is exactly how they have always behaved:
         | this gives the association the switch, not a new default.
         |
         | Neither ever rejects a file. A rule that fires holds it for review
         | and says which rule fired, and a human decides.
         */
        'risk_rule_same_wallet' => true,
        'risk_rule_same_phone_region' => true,
        /*
         | T-424 — the rest of «هوية/هاتف/محفظة/عنوان/إثبات/عملية مالية مكررة،
         | كثافة تعديلات». Same shape as the two above: a switch each, on, and
         | none of them ever rejects. The numbers were not given by the
         | association; they are settings so they move without a deploy.
         |
         | The address is the pin «حدّد الموقع» drops, compared after rounding
         | to this many decimals (4 is about eleven metres). There is no
         | house-number column to compare instead.
         */
        'risk_rule_same_address' => true,
        'risk_rule_same_document' => true,
        'risk_rule_edit_density' => true,
        'risk_edit_density_count' => 10,
        'risk_edit_density_hours' => 24,
        'risk_address_decimals' => 4,

        /*
         | T-437 — «تنبيه عند سلوك غير معتاد». How many searches by national ID
         | one account may make in one clock hour, and how many new files one
         | delegate may open in one day, before the security desk is told.
         | The association gave no numbers: these are starting values for it
         | to change. The desk is told when the count goes past the number,
         | not when it reaches it. 0 turns that rule off. The alert stops
         | nothing.
         |
         | T-450 — 60 and 40, replacing 30 and 25.
         */
        'unusual_national_id_searches_per_hour' => 60,
        'unusual_new_files_per_day' => 40,

        /*
         | T-425 — «فشل الإرسال يظهر ويعاد حسب سياسة Retry». How many times a
         | notification is tried in all, the first send included, and the wait
         | before the next try, which grows with each one (10, 20, 30 …). Not
         | given by the association; settings so they move without a deploy.
         */
        'notification_retry_max_attempts' => 3,
        'notification_retry_backoff_minutes' => 10,
        // T-429 — how long a row stays held by the sender that took it. Long
        // enough for a slow mail server, short enough that a sender which died
        // mid-send frees the row before the next try is due.
        'notification_send_lease_minutes' => 10,

        /*
         | T-438 — short messages through MTN Syria. Off until the association
         | turns it on, and off whatever this says while the server has no
         | gateway credentials. Which notices go by SMS is each template's
         | own row since T-480 (notification_templates); out of the box the
         | household's own «money was sent to you». There is no login or
         | verification code sent by message anywhere in the system
         | (two-factor is an authenticator app, T-38).
         */
        'sms_enabled' => false,

        'anonymise_admin_allowed' => false,
        /*
         | T-476 — «تمت إحالة البندين 21 و22 إلى الهيئة الشرعية لبيان الحكم
         | الشرعي… وحتى ذلك الحين، لا يتم تحويل الأموال المقيدة تلقائياً إلى
         | الصندوق العام أو إتاحة الحوالات غير المطابقة للصرف», 15 December.
         |
         | On: money a donor gave to a named family or campaign is not placed as
         | general money, a campaign's surplus is not released, and a statement
         | line recorded from «متبرع غير معروف» is not placed. It all stays where
         | it is, shown as held. A switch because the ruling may confirm T-434
         | and T-435 as built; who may lift it is ManageSettings::maySwitch().
         */
        'sharia_hold' => true,
        /*
         | T-78 — the share of a family's monthly need the donor is asked for.
         | 100 means the whole need, which is what the system did before this
         | existed, so nothing changes until the association lowers it. A region
         | may hold its own share, and overrides this one.
         */
        'funding_target_percent' => 100,
        // Whether the sufficiency note («الكفاية التامة … والحملة تمثّل …»)
        // appears above a family on the public list, and in the basket. Two
        // switches, because the association asked for each place separately.
        'show_sufficiency_note' => true,
        'show_sufficiency_note_in_basket' => true,
        /*
         | T-82 — the last four digits of the household's own account, shown to
         | a donor. Asked for on 13 October so a donor can satisfy themselves
         | that the family they are funding or visiting is the family they
         | meant, and granted on their instruction: «والتحويل يتم لصندوق سنابل
         | وليس للفقير مباشرة», so it identifies and never pays.
         |
         | On by default because that is what they asked for, and a switch
         | because their own privacy policy (clause 4, adopted the same day)
         | forbids disclosing a beneficiary's data «بما يؤدي إلى التعرف عليهم»
         | — so the association can close it again without a deploy.
         */
        'show_wallet_last4' => true,
        /*
         | T-83 — whether a family's monthly funding appears on that family's
         | own campaign, asked for on 13 October: «خيار اظهار او اخفاء التمويل
         | الشهري مكان الحمله الخاصة بالمحتاج». A campaign answers a one-off
         | cost and the monthly need goes on beside it, so the association can
         | have both on the page or the campaign alone.
         */
        'show_monthly_funding_on_campaign' => true,

        /*
         | T-101 — what a donor is told about a household, decided field by
         | field on 15 October.
         |
         | The association asked for the whole file; the answer was that a
         | village plus a family size plus one named illness converges on one
         | household, and that every published field narrows the set further.
         | They then named the fields they wanted, and these are those fields —
         | each behind its own switch, because the one thing their own privacy
         | policy (clause 4) cannot allow is a disclosure that cannot be
         | withdrawn without a deploy.
         |
         | All six open by default, because they asked for all six. Nothing
         | here publishes free text: every value below is a count, a band or a
         | label out of a list, so no sentence a researcher typed for the
         | committee can reach a donor through any of them. That is why they
         | could be opened by default at all.
         */
        'show_household_profile' => true,
        'show_housing_detail' => true,
        'show_debt_amount' => true,
        'show_health_condition' => true,
        'show_possessions' => true,
        'show_dependents' => true,
        // T-205 — نوع الكفالة على بطاقة المتبرع: يتيم, أرملة, طالب علم.
        'show_sponsorship_kind' => true,

        /*
         | T-160 — «يقبل الزيارة نعم لا, ونقدر نوقفها او نفعلها», 30 October.
         |
         | The family is asked on the dossier whether they will receive a
         | donor, and no answer is not a yes. The row says which of the two it
         | is; this switch takes the whole row off every page at once.
         */
        'show_visit_consent' => true,

        /*
         | T-161 — «نحتاج نكتب عبارة: تم التأكد من عدم تكرار الرقم الوطني
         | للعائلة», 30 October.
         |
         | The line is a claim about this file, so it is only made where it is
         | true: the number was stored and hashed, and rule 11's unique index
         | refused any second file carrying it. A file whose personal data has
         | been destroyed no longer holds one, and says nothing.
         */
        'show_duplicate_check' => true,

        /*
         | T-106 — «وضروري شرح»، 16 October. A paragraph written for the
         | donor, which no family has until somebody writes one and somebody
         | who may approve a file signs it off. The switch closes it again
         | for every family at once.
         */
        'show_story' => true,

        /*
         | The heading above it. The association offered four wordings on 16
         | October and chose none, so it is a setting rather than a line of
         | code: they pick on the settings screen, and change their mind
         | without a release.
         */
        'story_title' => 'hope',

        /*
         | T-436 — item 24: the impact report printed for large donors and
         | partner bodies shows aggregates only, and any count below a
         | threshold the association sets (default 5) is hidden. A count from
         | 1 to this number less one is printed as «أقل من 5», and an amount
         | whose families are hidden is hidden with them.
         */
        'impact_report_min_cell' => 5,

        /*
         | T-487 — المسار التطوعي (ت17). السنُّ الأدنى، ومدّة رمز التحقق من
         | الهاتف وعدد محاولاته، وقائمة المهارات بكلمات المواصفة نفسها، وقائمة
         | المهارات الحساسة فارغةٌ حتى تسمّيها الجمعية.
         */
        'volunteer_min_age' => 18,
        'volunteer_code_minutes' => 10,
        'volunteer_code_attempts' => 5,
        'volunteer_skills' => ['سباكة', 'كهرباء', 'نجارة', 'دهان', 'تدريس وتقوية', 'تصوير', 'تحرير', 'تنظيف وتجهيز', 'نقل'],
        'volunteer_sensitive_skills' => [],
    ],

    /*
     | T-383 — شام كاش.
     |
     | لا قيمةَ هنا: الثلاثةُ تُقرأُ من بيئةِ الخادمِ وحدَها. المفتاحُ السرّيُّ
     | يُعمّي كلَّ حمولةٍ ويفكُّ كلَّ إشعار, فتسرّبُه انتحالٌ لهويّتِنا عندَهم,
     | ولذلك لا يُكتَبُ في المستودعِ ولا في سجلٍّ ولا في رسالة.
     |
     | «testers» هو ما يجعلُ التجربةَ تجربة: ما دامتِ القائمةُ غيرَ فارغة, لا
     | يرى زرَّ الدفعِ إلّا أصحابُ هذه الحسابات, ولو كانتِ البوابةُ مفتوحة.
     | تُفرَّغُ حينَ يصيرُ الدفعُ للناسِ جميعاً.
     */
    'shamcash' => [
        'base_url' => env('SHAMCASH_BASE_URL'),
        'agent_key' => env('SHAMCASH_AGENT_KEY'),
        'secret_key' => env('SHAMCASH_SECRET_KEY'),
    ],
];
