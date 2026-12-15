<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="{{ config('brand.colors.primary') }}">
    <link rel="manifest" href="{{ route('field.manifest') }}">
    <link rel="icon" type="image/png" href="{{ config('brand.icons.favicon') }}">
    <link rel="apple-touch-icon" href="{{ config('brand.icons.apple_touch') }}">
    <title>{{ __('sanabel.field.title') }} — {{ __('sanabel.app_name') }}</title>

    {{-- The identity typeface, self-hosted: the field app has to work with no network. --}}
    @vite(['resources/css/app.css', 'resources/js/field.js'])
</head>
<body class="min-h-screen">
<div class="mx-auto max-w-2xl px-4 py-6" x-data="fieldApp()" x-init="boot()">
    <header class="mb-6 flex items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            {{-- The symbol only: this header has no room for the full lockup. --}}
            <x-brand.logo variant="symbol" :height="36" />
            <h1 class="text-lg font-bold">{{ __('sanabel.field.title') }}</h1>
        </div>

        <div class="flex shrink-0 items-center gap-2">
        {{-- The delegate always knows whether the device is online. --}}
        <span
            class="badge shrink-0"
            :class="online
                ? 'bg-brand-50 text-brand-700 dark:bg-brand-900/50 dark:text-brand-100'
                : 'bg-gold-100 text-gold-800 dark:bg-gold-900/50 dark:text-gold-100'"
        >
            <span class="inline-block h-2 w-2 rounded-full" :class="online ? 'bg-brand-600' : 'bg-gold-500'"></span>
            <span x-text="online ? '{{ __('sanabel.field.online') }}' : '{{ __('sanabel.field.offline') }}'"></span>
        </span>

        {{--
            T-120 — a delegate's phone is the one most likely to be lent,
            lost or handed over, and it had no way to sign out either.
        --}}
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="btn-secondary !px-3 !py-1.5 text-sm">
                {{ __('sanabel.public.logout') }}
            </button>
        </form>
        </div>
    </header>

    {{--
        T-329 — the app is installable, but no browser can be relied on to say
        so: Safari never offers, and Chrome decides by its own heuristics. So
        the page asks, once, and the delegate may put it off.
    --}}
    <div class="card mb-6 space-y-2" x-show="showInstall" x-cloak data-testid="install-card">
        <p class="font-medium">{{ __('sanabel.field.install_title') }}</p>
        <p class="text-sm opacity-90">{{ __('sanabel.field.install_help') }}</p>

        {{-- Android and desktop Chrome: our own button, on the event we kept. --}}
        <div class="flex flex-wrap items-center gap-2" x-show="installable">
            <button type="button" class="btn-primary" @click="installNow()">
                {{ __('sanabel.field.install_now') }}
            </button>
            <button type="button" class="text-sm underline" @click="dismissInstall()">
                {{ __('sanabel.field.install_later') }}
            </button>
        </div>

        {{-- iOS offers no prompt at all, so the two steps are spelled out. --}}
        <div class="space-y-2" x-show="! installable">
            <p class="text-sm">{{ __('sanabel.field.install_ios_help') }}</p>
            <button type="button" class="text-sm underline" @click="dismissInstall()">
                {{ __('sanabel.field.install_later') }}
            </button>
        </div>
    </div>

    <div class="alert-warning mb-6 flex-col !items-stretch" x-show="pending > 0" x-cloak role="status">
        <p class="font-medium">
            <span class="tabular" x-text="pending"></span> {{ __('sanabel.field.queued') }}
        </p>
        <p class="text-sm opacity-90">{{ __('sanabel.field.queue_help') }}</p>
        <div>
            <button type="button" class="btn-primary mt-1" :disabled="!online || syncing" @click="syncNow()">
                <span x-text="syncing ? '{{ __('sanabel.field.syncing') }}' : '{{ __('sanabel.field.sync_now') }}'"></span>
            </button>
        </div>
    </div>

    {{--
        T-350 — the way into a new family file, and back into one left
        half-filled. Both sit above the visit form rather than behind a menu:
        a delegate standing in a doorway should not have to look for either.
    --}}
    <div class="card mb-6 space-y-3" x-show="mode === 'visit'" x-cloak data-testid="family-entry">
        <button type="button" class="btn-primary w-full justify-center" @click="startFamily()">
            {{ __('sanabel.field.new_family') }}
        </button>

        <template x-if="families.length">
            <div class="space-y-2">
                <p class="text-sm font-medium">
                    <span class="tabular" x-text="families.length"></span>
                    {{ __('sanabel.field.families_on_device') }}
                </p>

                <template x-for="entry in families" :key="entry.client_uuid">
                    <button type="button"
                            class="flex w-full items-center justify-between gap-3 rounded-lg border px-3 py-2 text-start text-sm"
                            style="border-color: var(--border);"
                            @click="resumeFamily(entry)">
                        <span x-text="entry.values?.beneficiaries?.first_name || '{{ __('sanabel.field.resume_family') }}'"></span>

                        {{-- The countdown of T-348: seven days end in a
                             warning the delegate read, never in work that
                             disappeared overnight. --}}
                        <span class="shrink-0 text-xs" style="color: var(--text-muted);"
                              x-show="daysLeft(entry.queued_at) <= 4"
                              x-text="@js(__('sanabel.field.days_left', ['count' => ':n'])).replace(':n', daysLeft(entry.queued_at))"></span>
                    </button>
                </template>
            </div>
        </template>
    </div>

    @include('field._family-form')

    <form class="card space-y-5" x-show="mode === 'visit'" x-cloak @submit.prevent="save()">
        <label class="block">
            <span class="field-label">{{ __('sanabel.field.case') }}</span>
            <select x-model="form.beneficiary_id" class="field" required>
                <option value="">{{ __('sanabel.field.choose_case') }}</option>
                @foreach ($cases as $case)
                    <option
                        value="{{ $case->id }}"
                        data-updated="{{ $case->updated_at?->toIso8601String() }}"
                    >{{ $case->file_number }} — {{ $case->first_name }}</option>
                @endforeach
            </select>
        </label>

        <label class="block">
            <span class="field-label">{{ __('sanabel.field.visited_at') }}</span>
            <input type="datetime-local" x-model="form.visited_at" class="field" required>
            {{--
                A native datetime input is drawn by the browser in the browser's
                own UI language, which the page cannot set: on a device running
                in English it reads 09/23/2026 under an Arabic label. The value
                is repeated here in Arabic so the delegate is never guessing
                which number is the day.
            --}}
            <span class="mt-1 block text-xs" style="color: var(--text-muted);" x-text="readableVisitedAt()"></span>
        </label>

        <label class="block">
            <span class="field-label">{{ __('sanabel.field.note') }}</span>
            <textarea x-model="form.note_ar" rows="4" class="field"></textarea>
        </label>

        <label class="block">
            <span class="field-label">{{ __('sanabel.field.recommendation') }}</span>
            <select x-model="form.recommendation" class="field">
                <option value="approve">{{ __('sanabel.field.recommend_approve') }}</option>
                <option value="reject">{{ __('sanabel.field.recommend_reject') }}</option>
                <option value="revisit">{{ __('sanabel.field.recommend_revisit') }}</option>
            </select>
        </label>

        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" x-model="form.is_reassessment" class="rounded" style="accent-color: var(--accent);">
            {{ __('sanabel.field.is_reassessment') }}
        </label>

        {{-- Optional, and said to be optional. No signal, or a family who
             would rather not, and the visit is complete without it. --}}
        <div class="rounded-xl border p-3" style="border-color: var(--border);">
            <div class="flex items-center justify-between gap-3">
                <span class="field-label mb-0">{{ __('sanabel.field.location') }}</span>

                <button type="button" class="btn-secondary text-sm" x-on:click="captureLocation()"
                        x-text="locating ? @js(__('sanabel.field.locating')) : @js(__('sanabel.field.locate'))"></button>
            </div>

            <p class="mt-2 text-xs" style="color: var(--text-muted);"
               x-text="form.latitude ? @js(__('sanabel.field.located')) : @js(__('sanabel.field.location_help'))"></p>

            <button type="button" class="mt-2 text-xs underline" x-show="form.latitude" x-cloak
                    x-on:click="form.latitude = null; form.longitude = null">
                {{ __('sanabel.field.clear_location') }}
            </button>
        </div>

        <button type="submit" class="btn-primary w-full">{{ __('sanabel.field.save') }}</button>

        <p class="text-xs" style="color: var(--text-muted);">{{ __('sanabel.field.save_help') }}</p>
    </form>

    <p class="mt-4 text-sm font-medium" style="color: var(--accent);" x-text="message" x-show="message" x-cloak></p>
</div>

<script>
    function fieldApp() {
        return {
            online: navigator.onLine,
            pending: 0,
            syncing: false,
            locating: false,
            message: '',

            // T-329 — install card state.
            installable: false,
            showInstall: false,

            /*
             | T-350 — adding a whole family from the field.
             |
             | `mode` is which screen is open: the visit form this page has
             | always carried, or the family file drawn from the schema.
             | `values` is keyed by table, exactly as the schema is, so saving
             | is a copy and not a translation.
             */
            mode: 'visit',
            schema: { steps: [] },
            lists: {},
            limits: {
                unsent_families: 25, warn_at: 20, keep_unsent_days: 7,
                // T-354 — replaced by the server's own numbers at sign-in.
                attachments_per_family: 6, attachment_max_bytes: 6 * 1024 * 1024,
                attachment_long_edge: 1600, attachment_quality: 0.72,
                attachments_wifi_only: true,
            },
            stepIndex: 0,
            values: {},
            rowsByTable: {},
            familyUuid: null,
            families: [],
            // T-354 — the papers photographed for the family being filled in,
            // and how many are waiting across every family on this device.
            papers: [],
            papersWaiting: 0,
            sendingPapers: false,
            wifiOnly: true,
            form: {
                beneficiary_id: '',
                visited_at: new Date().toISOString().slice(0, 16),
                note_ar: '',
                recommendation: 'approve',
                is_reassessment: false,
                latitude: null,
                longitude: null,
            },

            /**
             * The device's own position, asked for only when the delegate
             * presses the button. Refusing it, or having no fix, leaves the
             * visit exactly as valid.
             */
            captureLocation() {
                if (! navigator.geolocation) {
                    this.message = @js(__('sanabel.field.location_unavailable'));

                    return
                }

                this.locating = true

                navigator.geolocation.getCurrentPosition(
                    (position) => {
                        this.form.latitude = Number(position.coords.latitude.toFixed(7))
                        this.form.longitude = Number(position.coords.longitude.toFixed(7))
                        this.locating = false
                    },
                    () => {
                        this.locating = false
                        this.message = @js(__('sanabel.field.location_unavailable'));
                    },
                    { enableHighAccuracy: true, timeout: 10000 },
                )
            },

            get currentStep() {
                return this.schema.steps[this.stepIndex] || { groups: [] }
            },

            labelFor(field) {
                return field.label || field.name
            },

            /*
             | A select reads the words the schema brought with it. The key is
             | the field's own name when the association names a list after the
             | field, which is the common case, and the list is empty rather
             | than invented when it is not.
             */
            optionsFor(field) {
                return this.lists[field.name] || this.lists[field.list] || {}
            },

            rows(group) {
                this.rowsByTable[group.table] ||= []

                return this.rowsByTable[group.table]
            },

            addRow(group) {
                this.rows(group).push(Object.fromEntries(group.fields.map((f) => [f.name, f.default ?? ''])))
            },

            removeRow(group, index) {
                this.rows(group).splice(index, 1)
            },

            /*
             | Fetched once where there is a network and kept on the device.
             | It holds no family, so it lives in ordinary storage rather than
             | in the sealed queue; what it would tell somebody who read it is
             | which questions the association asks.
             */
            async loadSchema() {
                try {
                    /*
                     | `referrerPolicy` is not decoration. This application
                     | sends `Referrer-Policy: no-referrer` on every response,
                     | so a browser attaches no `Referer` to anything — and
                     | Sanctum decides a request comes from our own front end
                     | by reading `Referer` or `Origin`. A browser sends
                     | `Origin` on a POST and not on a same-origin GET, so the
                     | queue's POST authenticates and this GET would answer 401
                     | for ever, on the live site only: the suite calls the
                     | route directly, where no header policy applies.
                     |
                     | Asking for the referrer on this one request overrides the
                     | document's policy for it alone. Our addresses still reach
                     | nobody else.
                     */
                    const response = await fetch('/api/field/form', {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        referrerPolicy: 'same-origin',
                    })

                    if (response.ok) {
                        const body = await response.json()
                        localStorage.setItem('sanabel:field-form', JSON.stringify(body))
                        this.applySchema(body)

                        return
                    }
                } catch {
                    // No network. The copy on the device is the whole point.
                }

                try {
                    const kept = localStorage.getItem('sanabel:field-form')

                    if (kept) {
                        this.applySchema(JSON.parse(kept))
                    }
                } catch {
                    // Storage refused, which a private window does.
                }
            },

            applySchema(body) {
                this.schema = { steps: body.steps || [] }
                this.lists = body.lists || {}
                this.limits = body.limits || this.limits
            },

            /** Starts a file, or refuses when the device is already full. */
            async startFamily() {
                if (! this.schema.steps.length) {
                    this.message = @js(__('sanabel.field.form_unavailable'));

                    return
                }

                const unsent = await window.SanabelField.unsentFamilies()

                if (unsent >= this.limits.unsent_families) {
                    this.message = @js(__('sanabel.field.device_full', ['count' => ':n'])).replace(':n', unsent)

                    return
                }

                if (unsent >= this.limits.warn_at) {
                    this.message = @js(__('sanabel.field.device_nearly_full', ['count' => ':n'])).replace(':n', unsent)
                }

                this.familyUuid = null
                this.papers = []
                this.values = {}
                this.rowsByTable = {}
                this.stepIndex = 0
                this.mode = 'family'
                this.prepareStep()
                await this.refreshPapers()
            },

            /** Every table on this step gets an object before anything binds to it. */
            prepareStep() {
                for (const group of this.currentStep.groups) {
                    if (group.repeats) {
                        this.rowsByTable[group.table] ||= []

                        continue
                    }

                    this.values[group.table] ||= {}

                    for (const field of group.fields) {
                        if (this.values[group.table][field.name] === undefined) {
                            // T-482 — a box the form says starts ticked («معال») does.
                            // T-484 — and a list the form says starts chosen.
                            this.values[group.table][field.name] = field.default ?? (field.type === 'bool' ? false : '')
                        }
                    }
                }
            },

            /*
             | Saved on every move between steps, for the reason T-331 found on
             | the desk: the back button is a page, and a study that lives only
             | in the open form is a study one gesture from gone. Here it is
             | worse — the gesture happens in a house, hours from the office.
             */
            async saveFamily(quiet = false) {
                const family = {
                    client_uuid: this.familyUuid,
                    reached_step: this.stepIndex + 1,
                    values: this.values,
                    rows: this.rowsByTable,
                }

                try {
                    const saved = await window.SanabelField.queueFamily(family, this.limits)
                    this.familyUuid = saved.client_uuid

                    if (! quiet) {
                        this.message = @js(__('sanabel.field.family_saved'));
                    }
                } catch (error) {
                    this.message = error.name === 'DeviceFull'
                        ? @js(__('sanabel.field.device_full', ['count' => ':n'])).replace(':n', error.room)
                        : String(error.message || error)
                }
            },

            /*
             | Moved first, then saved. `reached_step` is where the delegate
             | is, which is where reopening the file must put them; saving
             | before the move stored the step they had just left, so a file
             | picked up again opened one page behind.
             */
            async nextStep() {
                this.stepIndex = Math.min(this.stepIndex + 1, this.schema.steps.length - 1)
                this.prepareStep()
                await this.saveFamily(true)
            },

            async previousStep() {
                this.stepIndex = Math.max(0, this.stepIndex - 1)
                this.prepareStep()
                await this.saveFamily(true)
            },

            async finishFamily() {
                await this.saveFamily(true)
                this.message = @js(__('sanabel.field.family_finished'));
                this.mode = 'visit'
                await this.refreshFamilies()
            },

            async refreshFamilies() {
                this.families = await window.SanabelField.pendingFamilies()
            },

            /*
             | T-354 — the papers.
             |
             | The limits are the server's; the switch is the delegate's and is
             | remembered on this device, because a delegate who turns it off
             | at the start of a day should not have to turn it off again at
             | every house. Browser storage can throw or come back empty, so
             | the default stands when it does.
             */
            async refreshPapers() {
                this.papers = this.familyUuid
                    ? await window.SanabelField.papersFor(this.familyUuid)
                    : []
                this.papersWaiting = await window.SanabelField.papersWaiting()
            },

            async attachPapers(event) {
                // The file lands on the device before anything else: the
                // family may not have an identifier yet, and a photograph
                // taken in a house is not worth losing to that.
                if (! this.familyUuid) {
                    await this.saveFamily(true)
                }

                for (const file of Array.from(event.target.files || [])) {
                    try {
                        await window.SanabelField.queuePaper(this.familyUuid, file, this.limits)
                    } catch (error) {
                        this.message = error.name === 'PaperRefused' && error.reason === 'full'
                            ? @js(__('sanabel.field.attachments_full', ['count' => ':n'])).replace(':n', error.limit)
                            : (error.name === 'PaperRefused'
                                ? @js(__('sanabel.field.attachment_too_large', ['mb' => ':n'])).replace(':n', Math.round(error.limit / 1024 / 1024))
                                : String(error.message || error))

                        break
                    }
                }

                // So the same paper can be chosen again after it was removed.
                event.target.value = ''
                await this.refreshPapers()
            },

            async dropPaper(id) {
                await window.SanabelField.removePaper(id)
                await this.refreshPapers()
            },

            async sendPapersNow(force = true) {
                this.sendingPapers = true

                try {
                    const result = await window.SanabelField.sendPapers({
                        force,
                        wifiOnly: this.wifiOnly,
                    })

                    if (! result.held_back && force) {
                        this.message = result.failed
                            ? @js(__('sanabel.field.attachments_failed'))
                            : @js(__('sanabel.field.attachments_sent'));
                    }
                } finally {
                    this.sendingPapers = false
                    await this.refreshPapers()
                }
            },

            toggleWifiOnly() {
                this.wifiOnly = ! this.wifiOnly

                try {
                    localStorage.setItem('sanabel.field.wifi_only', this.wifiOnly ? '1' : '0')
                } catch (error) {
                    // A private window, or storage the browser has blocked.
                    // The switch still works for this session.
                }
            },

            /** The house itself, recorded the same way a visit records where it happened. */
            locateHome() {
                if (! navigator.geolocation) {
                    this.message = @js(__('sanabel.field.location_unavailable'));

                    return
                }

                this.locating = true

                navigator.geolocation.getCurrentPosition(
                    (position) => {
                        this.values.beneficiaries = this.values.beneficiaries || {}
                        this.values.beneficiaries.latitude = Number(position.coords.latitude.toFixed(7))
                        this.values.beneficiaries.longitude = Number(position.coords.longitude.toFixed(7))
                        this.locating = false
                        this.saveFamily(true)
                    },
                    () => {
                        this.locating = false
                        this.message = @js(__('sanabel.field.location_unavailable'));
                    },
                    { enableHighAccuracy: true, timeout: 10000 },
                )
            },

            clearHomeLocation() {
                this.values.beneficiaries = this.values.beneficiaries || {}
                this.values.beneficiaries.latitude = null
                this.values.beneficiaries.longitude = null
                this.saveFamily(true)
            },

            daysLeft(queuedAt) {
                return window.SanabelField.daysLeft(queuedAt, this.limits)
            },

            /** Opens a file saved earlier, at the step it was left on. */
            async resumeFamily(entry) {
                this.familyUuid = entry.client_uuid
                this.values = entry.values || {}
                this.rowsByTable = entry.rows || {}
                this.stepIndex = Math.max(0, (entry.reached_step || 1) - 1)
                this.mode = 'family'
                this.prepareStep()
                await this.refreshPapers()
            },

            async boot() {
                window.SanabelField.watchConnection((online) => { this.online = online })
                window.addEventListener('sanabel:queue-changed', () => this.refreshPending())
                this.watchInstall()
                await this.refreshPending()
                await this.loadSchema()
                // Forgets what has been sent, and what ran out of days.
                await window.SanabelField.sweep(this.limits)
                await this.refreshFamilies()

                // T-354 — the delegate's own switch, and a quiet attempt at
                // whatever is waiting: on a wireless network it goes now.
                this.wifiOnly = this.limits.attachments_wifi_only

                try {
                    const kept = localStorage.getItem('sanabel.field.wifi_only')

                    if (kept !== null) {
                        this.wifiOnly = kept === '1'
                    }
                } catch (error) {
                    // Blocked or private: the server's default stands.
                }

                await this.refreshPapers()

                if (this.online) {
                    await this.sendPapersNow(false)
                }
            },

            /*
             * T-329 — the card appears for a delegate who has not installed
             * the app: on Chrome once it offers us the prompt, and on iOS
             * straight away, because iOS never offers one.
             */
            watchInstall() {
                if (window.SanabelField.isStandalone() || this.installDismissed()) {
                    return
                }

                this.installable = false
                this.showInstall = window.SanabelField.isIos()

                window.addEventListener('sanabel:installable', () => {
                    this.installable = true
                    this.showInstall = true
                })

                window.addEventListener('sanabel:installed', () => {
                    this.showInstall = false
                    this.message = @js(__('sanabel.field.installed'));
                })
            },

            /** Putting the card off is a convenience, so a lost note costs nothing. */
            installDismissed() {
                try {
                    return localStorage.getItem('sanabel:install-dismissed') === '1'
                } catch {
                    return false
                }
            },

            dismissInstall() {
                this.showInstall = false

                try {
                    localStorage.setItem('sanabel:install-dismissed', '1')
                } catch {
                    // A private window forgets; the card simply returns next time.
                }
            },

            async installNow() {
                if (await window.SanabelField.promptInstall()) {
                    this.showInstall = false

                    return
                }

                this.installable = false
            },

            async refreshPending() {
                this.pending = (await window.SanabelField.pendingVisits()).length
            },

            /** The chosen moment, spelled out in Arabic under the native input. */
            readableVisitedAt() {
                const at = new Date(this.form.visited_at)

                if (Number.isNaN(at.getTime())) {
                    return ''
                }

                return at.toLocaleString('ar', {
                    weekday: 'long', year: 'numeric', month: 'long',
                    day: 'numeric', hour: '2-digit', minute: '2-digit',
                })
            },

            async save() {
                const option = document.querySelector(`option[value="${this.form.beneficiary_id}"]`)

                await window.SanabelField.queueVisit({
                    ...this.form,
                    beneficiary_id: Number(this.form.beneficiary_id),
                    visited_at: new Date(this.form.visited_at).toISOString(),
                    // What this device last saw. The server flags a conflict if the
                    // case moved since, and stores the visit instead of overwriting.
                    base_version_at: option?.dataset.updated ?? null,
                })

                this.form.note_ar = ''
                this.form.latitude = null
                this.form.longitude = null
                this.message = @js(__('sanabel.field.saved_offline'));
                await this.refreshPending()

                if (this.online) {
                    await this.syncNow()
                }
            },

            async syncNow() {
                this.syncing = true

                try {
                    const result = await window.SanabelField.sync()

                    /*
                     | T-354 — and the families, in the same press.
                     |
                     | T-348 built this queue and T-351 the door it knocks on,
                     | and nothing called one from the other: a family filled
                     | in a house sat on the telephone for its seven days and
                     | was then forgotten. The order matters — a paper cannot
                     | be attached to a family the server has never seen.
                     */
                    const families = await window.SanabelField.syncFamilies()
                    const refused = families.refused ?? []

                    const landed = (families.accepted ?? []).length

                    /*
                     | م-٣ — and what became of the families, which is not the
                     | same question as whether the transfer worked. The file
                     | arrives waiting to be assessed (FieldFamilySync says so
                     | in its own words), and a delegate who reads «تمت
                     | المزامنة بنجاح» alone reads it as finished.
                     */
                    const tail = landed
                        ? ' ' + @js(__('sanabel.field.families_awaiting_assessment', ['count' => ':n'])).replace(':n', landed)
                        : ''

                    this.message = refused.length
                        ? refused[0].reason
                        : ((result.conflicts > 0
                            ? @js(__('sanabel.field.synced_with_conflicts'))
                            : @js(__('sanabel.field.synced'))) + tail)

                    await this.sendPapersNow(false)
                } catch (e) {
                    this.message = @js(__('sanabel.field.sync_failed'));
                } finally {
                    this.syncing = false
                    await this.refreshPending()
                    await this.refreshFamilies()
                    await this.refreshPapers()
                }
            },
        }
    }
</script>
</body>
</html>
