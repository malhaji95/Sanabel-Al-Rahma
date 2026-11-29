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

    <form class="card space-y-5" @submit.prevent="save()">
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

            async boot() {
                window.SanabelField.watchConnection((online) => { this.online = online })
                window.addEventListener('sanabel:queue-changed', () => this.refreshPending())
                this.watchInstall()
                await this.refreshPending()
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
                    this.message = result.conflicts > 0
                        ? @js(__('sanabel.field.synced_with_conflicts'))
                        : @js(__('sanabel.field.synced'));
                } catch (e) {
                    this.message = @js(__('sanabel.field.sync_failed'));
                } finally {
                    this.syncing = false
                    await this.refreshPending()
                }
            },
        }
    }
</script>
</body>
</html>
