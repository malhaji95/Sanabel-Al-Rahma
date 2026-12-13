{{--
    T-413 — «لازم يظهر رسائل خطأ بكل خطأ ظهر», 13 December, after the campaign
    form sat on «جاري رفع الملف...» with nothing else on the screen.

    Measured before it was written. With the real application, every answer the
    server gives — too large, wrong type, expired signature, limit reached, a
    server error — already reached the screen as a message on the file. What
    did not, and what left the button stuck for ever with no word at all:

      · Livewire's upload request has no timeout. On a 4G link that stalls,
        it waits for ever and so does the button.
      · The short requests that open and close every upload go through
        Livewire's ordinary channel, and when that channel cannot reach the
        server at all — the telephone dropped signal for a moment — Livewire
        records the failure and shows nothing.
      · A session that expired while the form was open answers 419, and
        Livewire asks, in English, whether to refresh.
      · And, since this change shrinks pictures in the browser, a telephone
        that cannot finish shrinking one never starts the upload at all.

    WHY THE MESSAGES ARE DRAWN HERE AND NOT AS FILAMENT NOTIFICATIONS. The first
    version used Filament's notifications. A Filament notification is rendered
    by a Livewire component — a request to the server — so the message about
    the network being down needed the network to be up. In a real outage it
    showed nothing for twenty-five seconds and nothing after the signal came
    back (measured in a real browser). So these few lines are built in the
    page, from text only, with no request at all.

    What it never does: release the save button. A form saved while its
    picture is half-sent would save without the picture, silently — the
    opposite of what was asked. It goes one step further where Filament does
    not: on a form with two picture fields Filament unlocks the button when
    the first is done, so a save is held here, with a message, while any file
    on the form is still in progress. Nor does it tell anyone to remove the file
    mid-upload: FilePond's cancel does nothing while Filament's upload runs, so
    the only remedy offered is one that works.

    Once per page: the panel navigates without reloading (->spa()), so the
    script is marked to run once and guards itself as well.
--}}
<script data-navigate-once>
    (() => {
        if (window.__sanabelUploadGuard) {
            return
        }

        window.__sanabelUploadGuard = true

        const words = @js([
            'offline_title' => __('sanabel.upload_guard.offline_title'),
            'offline_body' => __('sanabel.upload_guard.offline_body'),
            'expired' => __('sanabel.upload_guard.expired'),
            'slow_title' => __('sanabel.upload_guard.slow_title'),
            'slow_body' => __('sanabel.upload_guard.slow_body'),
            'prepare_title' => __('sanabel.upload_guard.prepare_title'),
            'prepare_body' => __('sanabel.upload_guard.prepare_body'),
            'wait_title' => __('sanabel.upload_guard.wait_title'),
            'wait_body' => __('sanabel.upload_guard.wait_body'),
            'close' => __('sanabel.upload_guard.close'),
        ])

        const watchdogMs = @js(max(5, (int) config('sanabel.media.upload_watchdog_seconds')) * 1000)

        /*
         | One box per kind of message, stacked at the foot of the screen. A
         | dropped signal fails every request on the page at once; one box is
         | the news, twenty are noise, so a kind already on screen is not
         | drawn twice. Text only (textContent), never markup.
         */
        const boxes = {}

        const restack = () => {
            let offset = 16

            Object.entries(boxes).forEach(([kind, box]) => {
                // The panel swaps the page body when it navigates; a box that
                // went with it holds no place in the stack.
                if (! box.isConnected) {
                    delete boxes[kind]

                    return
                }

                box.style.bottom = `${offset}px`
                offset += box.offsetHeight + 8
            })
        }

        // A telephone turned on its side rewraps the text, and the heights with it.
        window.addEventListener('resize', restack, { passive: true })

        const hide = (kind) => {
            boxes[kind]?.remove()
            delete boxes[kind]
            restack()
        }

        const show = (kind, title, body) => {
            if (boxes[kind]?.isConnected) {
                return
            }

            const box = document.createElement('div')

            box.setAttribute('role', 'alert')
            box.dataset.sanabelGuard = kind
            box.dir = 'rtl'
            box.style.cssText = [
                'position:fixed', 'inset-inline:1rem', 'z-index:2147483647',
                'max-width:32rem', 'margin-inline:auto', 'padding:0.875rem 1rem',
                'border-radius:0.75rem', 'border:1px solid #fca5a5',
                'background:#fef2f2', 'color:#7f1d1d', 'line-height:1.7',
                'box-shadow:0 10px 25px rgba(0,0,0,0.18)', 'font-size:0.9rem',
            ].join(';')

            const heading = document.createElement('strong')
            heading.textContent = title

            const text = document.createElement('p')
            text.textContent = body
            text.style.margin = '0.25rem 0 0.5rem'

            const close = document.createElement('button')
            close.type = 'button'
            close.textContent = words.close
            close.style.cssText = 'font-weight:600;text-decoration:underline;color:inherit;background:none;border:0;padding:0;cursor:pointer'
            close.addEventListener('click', () => hide(kind))

            box.append(heading, text, close)
            document.body.append(box)
            boxes[kind] = box
            restack()
        }

        /*
         | How many uploads the page has asked the server to open. A picture
         | still being shrunk on the device has not asked yet, so a busy period
         | with fewer openings than files in progress has a file stuck before
         | it ever left — which is how «still preparing» is told from «still
         | sending». A count and not a time: a second file chosen later must
         | not hide the first one stuck behind it.
         */
        let uploadsOpened = 0

        const watchRequests = () => {
            window.Livewire.hook('request', ({ payload, succeed, fail }) => {
                if (typeof payload === 'string') {
                    uploadsOpened += (payload.match(/"_startUpload"/g) || []).length
                }

                // The network is back: the message about it no longer holds.
                succeed(() => hide('offline'))

                fail(({ status, content, preventDefault }) => {
                    /*
                     | Livewire reports a request whose answer never came back
                     | as a 503 with no content at all; a real 503 from the
                     | server carries a page. Only the first is the network —
                     | and «never came back» is not «never arrived»: a save can
                     | reach the server and lose only its answer, which is why
                     | the message asks to check before trying again.
                     */
                    if (content === null) {
                        show('offline', words.offline_title, words.offline_body)

                        return
                    }

                    if (status === 419) {
                        preventDefault()

                        if (window.confirm(words.expired)) {
                            window.location.reload()
                        }
                    }
                })
            })
        }

        if (window.Livewire) {
            watchRequests()
        } else {
            document.addEventListener('livewire:init', watchRequests, { once: true })
        }

        /*
         | The upload itself. Filament announces the start and the end of a
         | form's uploads on the <form>, and the events do not bubble, so they
         | are heard on the way down rather than on the way up.
         |
         | FilePond marks each file with its state; «processing» is a file
         | still being prepared or sent. A form with two picture fields sends
         | «finished» when the FIRST is done, so the form is read again rather
         | than believed.
         */
        const processing = (form) => [...form.querySelectorAll('[data-filepond-item-state]')]
            .filter((item) => /(^|\s)processing(\s|$)/.test(item.dataset.filepondItemState || ''))
            .length

        // One watch per form for each busy period, from its FIRST file: a file
        // chosen later must not push back the alarm for one already stuck.
        const watches = new WeakMap()

        const settle = (form) => {
            clearTimeout(watches.get(form)?.timer)
            watches.delete(form)
            hide('slow')
            hide('prepare')
        }

        document.addEventListener('form-processing-started', (event) => {
            const form = event.target

            /*
             | Each file announces its own start. They are counted for the
             | period, because the question at the end is «did every file that
             | started also ask to be sent?» — a file that was sent and is done
             | must not stand in for one stuck before it left (measured: a
             | second picture that finished made a stuck first one read as a
             | slow network).
             */
            const current = watches.get(form)

            if (current) {
                current.started += 1

                return
            }

            const watch = { started: 1, openedBefore: uploadsOpened }

            watches.set(form, watch)

            watch.timer = setTimeout(() => {
                watches.delete(form)

                /*
                 | Only while a file is still in progress on a form still
                 | on the page. A field taken off the page with its upload
                 | (a modal closed, a section switched) leaves no file
                 | behind, and nothing to warn about.
                 */
                const inProgress = form.isConnected ? processing(form) : 0

                if (inProgress === 0) {
                    return
                }

                if (uploadsOpened - watch.openedBefore < watch.started) {
                    show('prepare', words.prepare_title, words.prepare_body)
                } else {
                    show('slow', words.slow_title, words.slow_body)
                }
            }, watchdogMs)
        }, true)

        document.addEventListener('form-processing-finished', (event) => {
            // A form with two picture fields says «finished» when the FIRST
            // is done; it is read again rather than believed.
            if (processing(event.target) === 0) {
                settle(event.target)
            }
        }, true)

        /*
         | And the save itself. Filament locks the save button while a form
         | uploads, but on a form with two picture fields it unlocks it when
         | the first one is done — measured on the gift card, where the save
         | button came back while the second picture was still being sent.
         | Saving then stores the form without that picture, silently. So a
         | save is held, and said so, while any file on the form is still in
         | progress. Heard on the way down, before Livewire's own handler on
         | the form.
         */
        document.addEventListener('submit', (event) => {
            const form = event.target

            if (form instanceof HTMLFormElement && processing(form) > 0) {
                event.preventDefault()
                event.stopImmediatePropagation()
                show('wait', words.wait_title, words.wait_body)
            }
        }, true)
    })()
</script>
