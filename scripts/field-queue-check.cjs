#!/usr/bin/env node

/*
 | T-348 — the field queue check.
 |
 | The family a delegate fills in with no signal lives in IndexedDB, sealed
 | with a key the browser holds and never hands back. None of that exists in
 | PHP, so none of it can be asserted in the Pest suite: there is no IndexedDB,
 | no Web Crypto and no browser there. The same reasoning as
 | `scripts/basket-race-check.php`, which proves outside the suite what the
 | suite cannot hold.
 |
 | So this drives a real browser against a real page and exercises the rules
 | the association fixed on 3 December:
 |
 |   - a family is written and read back, with its Arabic intact through the
 |     sealing and unsealing
 |   - editing a file that has not been sent keeps one record, not two
 |   - the device refuses a new family once it is full, before the delegate
 |     starts typing rather than after
 |   - the countdown to the day the device forgets an unsent file
 |   - signing out forgets everything, both queues and the key
 |
 | T-354 added the papers photographed in the house, which are the same kind
 | of thing and provable in the same place and nowhere else:
 |
 |   - a paper is sealed, written, and read back as its name and size with no
 |     bytes unsealed to draw the list
 |   - the seventh is refused, and so is one over two megabytes, each by name
 |   - nothing is sent by itself while the switch says «wireless only» and the
 |     browser does not say it is on one
 |   - a paper whose family has not reached the server is KEPT, not dropped
 |   - signing out forgets the papers too
 |
 | Run it against a database you can throw away:
 |
 |     php artisan migrate:fresh --seed
 |     php artisan serve --host=127.0.0.1 --port=8000 &
 |     node scripts/field-queue-check.cjs [email] [password]
 |
 | The port is not a free choice. T-354 found this script sitting on 8099,
 | where every call to the API answers 401: Sanctum's stateful list is
 | `127.0.0.1:8000` and the application URL, and a session cookie is only sent
 | as a session from a host on it. The page still loads, so the failure reads
 | as a hang rather than as a refusal.
 |
 | Exit code 0 means every rule held.
 */

const { chromium } = require('playwright')

const BASE = process.env.FIELD_CHECK_URL || 'http://127.0.0.1:8000'
const EMAIL = process.argv[2] || 'probe-delegate@example.test'
const PASSWORD = process.argv[3] || 'probe-password-1'

;(async () => {
    const browser = await chromium.launch({ args: ['--no-sandbox'] })
    const page = await browser.newPage()
    const pageErrors = []
    page.on('pageerror', (e) => pageErrors.push(String(e)))

    await page.goto(`${BASE}/login`, { waitUntil: 'networkidle' })
    await page.fill('#email', EMAIL)
    await page.fill('#password', PASSWORD)
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle' }),
        page.click('button[type=submit]'),
    ])

    await page.goto(`${BASE}/field`, { waitUntil: 'networkidle' })

    if (! page.url().endsWith('/field')) {
        console.error(`could not reach /field as ${EMAIL} — is that account a delegate?`)
        process.exit(1)
    }

    const result = await page.evaluate(async () => {
        const F = window.SanabelField

        if (! F?.queueFamily) {
            return { fatal: 'SanabelField.queueFamily is missing from the page' }
        }

        // Small on purpose: filling a device of twenty-five would prove the
        // same rule twenty-two times over.
        const limits = { unsent_families: 3, warn_at: 2, keep_unsent_days: 7 }
        const r = {}

        const first = await F.queueFamily({ first_name: 'عدنان', reached_step: 2 }, limits)
        r.wrote_one = await F.unsentFamilies() === 1
        const back = await F.pendingFamilies()
        r.read_back_arabic = back[0]?.first_name === 'عدنان'
        r.kept_the_step = back[0]?.reached_step === 2

        await F.queueFamily({ ...first, first_name: 'عدنان المصحّح' }, limits)
        r.edit_is_one_record = await F.unsentFamilies() === 1
        r.edit_took = (await F.pendingFamilies())[0]?.first_name === 'عدنان المصحّح'

        await F.queueFamily({ first_name: 'ب' }, limits)
        await F.queueFamily({ first_name: 'ج' }, limits)
        r.filled = await F.unsentFamilies() === 3

        try {
            await F.queueFamily({ first_name: 'د' }, limits)
            r.refuses_when_full = false
        } catch (e) {
            r.refuses_when_full = e.name === 'DeviceFull' && e.room === 3
        }

        r.countdown_fresh = F.daysLeft(new Date().toISOString(), limits) === 7
        r.countdown_warns = F.daysLeft(new Date(Date.now() - 6 * 86400000).toISOString(), limits) === 1
        r.countdown_expires = F.daysLeft(new Date(Date.now() - 8 * 86400000).toISOString(), limits) === 0

        /*
         | T-354 — the papers.
         |
         | Six and two megabytes are the association's numbers; three and four
         | kilobytes are used here, because filling a real device to prove a
         | limit proves it six times over.
         */
        const paperLimits = { attachments_per_family: 2, attachment_max_bytes: 4096 }
        const family = 'f1000000-0000-4000-8000-000000000001'
        const paper = (bytes, name) => new File([new Uint8Array(bytes)], name, { type: 'image/jpeg' })

        const firstPaper = await F.queuePaper(family, paper(512, 'هوية.jpg'), paperLimits)
        r.paper_written = firstPaper.held === 1
        const held = await F.papersFor(family)
        r.paper_name_kept = held[0]?.name === 'هوية.jpg' && held[0]?.size === 512
        r.paper_bytes_not_in_the_list = held[0]?.sealed === undefined

        try {
            await F.queuePaper(family, paper(8192, 'كبيرة.jpg'), paperLimits)
            r.refuses_a_large_paper = false
        } catch (e) {
            r.refuses_a_large_paper = e.name === 'PaperRefused' && e.reason === 'too_large'
        }

        await F.queuePaper(family, paper(256, 'عقد.jpg'), paperLimits)

        try {
            await F.queuePaper(family, paper(256, 'زائدة.jpg'), paperLimits)
            r.refuses_the_seventh = false
        } catch (e) {
            r.refuses_the_seventh = e.name === 'PaperRefused' && e.reason === 'full' && e.limit === 2
        }

        r.counts_what_waits = await F.papersWaiting() === 2

        // The headless browser reports no connection type at all, which is
        // «not known to be wireless» — and that is the case this has to hold.
        const quiet = await F.sendPapers({ wifiOnly: true })
        r.waits_for_wireless = quiet.held_back === true && quiet.sent === 0

        // Forced: the server is really asked, and really says the family has
        // not arrived. The paper has to survive that.
        const forced = await F.sendPapers({ force: true, wifiOnly: true })
        r.keeps_a_paper_whose_family_is_not_there = forced.sent === 0
            && await F.papersWaiting() === 2

        /*
         | T-400 — a real photograph, shrunk on the way in.
         |
         | The papers above are raw bytes wearing an image's name, which is
         | what proves the refusals: the browser cannot decode them, so they
         | pass through untouched and the ceiling catches them. This one is a
         | photograph the browser drew itself, large and noisy enough that
         | JPEG cannot talk it down to nothing — so what shrinks it is the
         | resize, which is the thing being proven.
         */
        const photograph = await new Promise((resolve) => {
            const c = document.createElement('canvas')
            c.width = 3000
            c.height = 2000
            const g = c.getContext('2d')
            const pixels = g.createImageData(c.width, c.height)

            for (let i = 0; i < pixels.data.length; i += 4) {
                pixels.data[i] = Math.random() * 255
                pixels.data[i + 1] = Math.random() * 255
                pixels.data[i + 2] = Math.random() * 255
                pixels.data[i + 3] = 255
            }

            g.putImageData(pixels, 0, 0)
            c.toBlob((b) => resolve(new File([b], 'هوية-كبيرة.jpeg', { type: 'image/jpeg' })), 'image/jpeg', 0.95)
        })

        const roomy = {
            attachments_per_family: 9,
            attachment_max_bytes: 6 * 1024 * 1024,
            attachment_long_edge: 1600,
            attachment_quality: 0.72,
        }
        const second = 'f1000000-0000-4000-8000-000000000002'

        await F.queuePaper(second, photograph, roomy)
        const stored = (await F.papersFor(second))[0]

        r.photograph_was_big_enough_to_matter = photograph.size > 1024 * 1024
        r.shrinks_a_photograph = stored.size < photograph.size / 3
        r.shrunk_paper_is_a_jpeg = stored.mime === 'image/jpeg' && stored.name.endsWith('.jpg')

        await F.removePaper((await F.papersFor(family))[0].id)
        r.paper_removed = await F.papersFor(family).then((list) => list.length === 1)

        await F.wipeDevice()
        r.signing_out_forgets = await F.unsentFamilies() === 0
        r.signing_out_forgets_papers = await F.papersWaiting() === 0

        return r
    })

    await browser.close()

    if (result.fatal) {
        console.error(result.fatal)
        process.exit(1)
    }

    const failed = Object.entries(result).filter(([, ok]) => ok !== true)

    for (const [rule, ok] of Object.entries(result)) {
        console.log(`${ok === true ? '  ok  ' : '  FAIL'}  ${rule}`)
    }

    if (pageErrors.length) {
        console.error('\npage errors:')
        pageErrors.forEach((e) => console.error('  ' + e))
    }

    if (failed.length || pageErrors.length) {
        process.exit(1)
    }

    console.log('\nevery rule held.')
})()
