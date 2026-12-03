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
 | Run it against a database you can throw away:
 |
 |     php artisan migrate:fresh --seed
 |     php artisan serve --host=127.0.0.1 --port=8099 &
 |     node scripts/field-queue-check.cjs [email] [password]
 |
 | Exit code 0 means every rule held.
 */

const { chromium } = require('playwright')

const BASE = process.env.FIELD_CHECK_URL || 'http://127.0.0.1:8099'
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

        await F.wipeDevice()
        r.signing_out_forgets = await F.unsentFamilies() === 0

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
