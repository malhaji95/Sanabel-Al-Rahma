import Alpine from 'alpinejs'

/*
 | T-14 — the delegate field app.
 |
 | A visit is written to IndexedDB the moment it is saved, whether or not there
 | is a network. The queue is drained whenever the browser comes back online.
 | Every queued visit carries a client_uuid generated here; the unique index on
 | the server is what makes a repeated push idempotent.
 */

const DB_NAME = 'sanabel-field'
const DB_VERSION = 3
const STORE = 'visits'
/*
 | T-348 — the second queue. The visit store of T-14 carried a note about a
 | family the office already knew; this carries the family itself: ten steps,
 | 186 fields and eight repeating lists, written in a house with no signal.
 */
const FAMILIES = 'families'
const KEYS = 'keys'
const KEY_ID = 'queue'

function openDb() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(DB_NAME, DB_VERSION)

        request.onupgradeneeded = () => {
            const db = request.result

            if (!db.objectStoreNames.contains(STORE)) {
                const store = db.createObjectStore(STORE, { keyPath: 'client_uuid' })
                store.createIndex('synced', 'synced', { unique: false })
            }

            if (!db.objectStoreNames.contains(FAMILIES)) {
                const families = db.createObjectStore(FAMILIES, { keyPath: 'client_uuid' })
                families.createIndex('synced', 'synced', { unique: false })
                families.createIndex('queued_at', 'queued_at', { unique: false })
            }

            if (!db.objectStoreNames.contains(KEYS)) {
                db.createObjectStore(KEYS, { keyPath: 'id' })
            }
        }

        request.onsuccess = () => resolve(request.result)
        request.onerror = () => reject(request.error)
    })
}

/**
 * T-348 — thrown when the device already holds as many unsent families as it
 * may. Declared up here because a class, unlike a function, is not hoisted:
 * `window.SanabelField` names it, and that line runs before the bottom of the
 * file is reached.
 */
export class DeviceFull extends Error {
    constructor(room) {
        super(`device holds ${room} unsent families`)
        this.name = 'DeviceFull'
        this.room = room
    }
}

function tx(db, mode, store = STORE) {
    return db.transaction(store, mode).objectStore(store)
}

function promisify(request) {
    return new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result)
        request.onerror = () => reject(request.error)
    })
}

/*
 | A phone carried into the field is lost or taken far more easily than a server
 | is breached, so a queued visit is encrypted before it is written.
 |
 | The key is generated in the browser and kept non-extractable: it is stored as
 | a CryptoKey, so no script on this origin can read its bytes back out. That is
 | not protection against someone holding the unlocked device, who can call our
 | own decrypt path; it removes the plaintext at rest, which is what a browser
 | can honestly offer without a passphrase the delegate would have to re-enter
 | with no network to check it against.
 */
async function queueKey(db) {
    const existing = await promisify(tx(db, 'readonly', KEYS).get(KEY_ID))

    if (existing?.key) {
        return existing.key
    }

    const key = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt'])
    await promisify(tx(db, 'readwrite', KEYS).put({ id: KEY_ID, key }))

    return key
}

async function seal(db, visit) {
    const iv = crypto.getRandomValues(new Uint8Array(12))
    const body = new TextEncoder().encode(JSON.stringify(visit))

    return {
        iv,
        sealed: new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, await queueKey(db), body)),
    }
}

async function unseal(db, record) {
    const body = await crypto.subtle.decrypt(
        { name: 'AES-GCM', iv: record.iv },
        await queueKey(db),
        record.sealed,
    )

    return JSON.parse(new TextDecoder().decode(body))
}

export async function queueVisit(visit) {
    const db = await openDb()

    const body = { ...visit, client_uuid: visit.client_uuid || crypto.randomUUID() }
    const { iv, sealed } = await seal(db, body)

    // client_uuid and synced stay in the clear: one is the key, the other the
    // index the queue is read by. Neither says anything about a family.
    await promisify(tx(db, 'readwrite').put({
        client_uuid: body.client_uuid,
        synced: 0,
        queued_at: new Date().toISOString(),
        iv,
        sealed,
    }))

    return body
}

export async function pendingVisits() {
    const db = await openDb()
    const all = await promisify(tx(db, 'readonly').getAll())

    return Promise.all(all.filter((record) => record.synced === 0).map((record) => unseal(db, record)))
}

async function markSynced(clientUuids) {
    const db = await openDb()
    const store = tx(db, 'readwrite')

    for (const uuid of clientUuids) {
        const record = await promisify(store.get(uuid))

        if (record) {
            record.synced = 1
            record.synced_at = new Date().toISOString()
            store.put(record)
        }
    }
}

/**
 * Pushes the whole queue in one request. A visit stays in IndexedDB until the
 * server confirms it, so a failed or partial sync simply retries next time.
 */
export async function sync() {
    const queue = await pendingVisits()

    if (queue.length === 0) {
        return { synced: 0, conflicts: 0 }
    }

    const response = await fetch('/api/visits/sync', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        },
        credentials: 'same-origin',
        body: JSON.stringify({ visits: queue }),
    })

    if (!response.ok) {
        throw new Error(`sync failed: ${response.status}`)
    }

    const result = await response.json()
    await markSynced(Object.keys(result.visit_ids ?? {}))

    return result
}

export function watchConnection(onChange) {
    const report = () => onChange(navigator.onLine)

    window.addEventListener('online', async () => {
        report()

        try {
            await sync()
        } catch {
            // Still offline in practice — the queue waits for the next attempt.
        }

        window.dispatchEvent(new CustomEvent('sanabel:queue-changed'))
    })

    window.addEventListener('offline', report)
    report()
}

/*
 | T-329 — installing the app.
 |
 | We had left this to the browser, and the browser is not dependable about it:
 | Safari never offers to install anything, and Chrome decides for itself
 | whether to say so, by how often the page has been visited. So a delegate
 | could carry a phone for weeks without ever learning the app can live on the
 | home screen — and the app is only useful offline once it has been opened at
 | least once with a network.
 |
 | Chrome fires `beforeinstallprompt`; we hold on to it and offer our own
 | button. iOS fires nothing, so there the page says the two steps out loud.
 */
let installEvent = null

export function isStandalone() {
    return window.matchMedia('(display-mode: standalone)').matches
        || window.navigator.standalone === true
}

/** iPadOS reports itself as a Mac, and only the touch count gives it away. */
export function isIos() {
    return /iphone|ipad|ipod/i.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
}

export async function promptInstall() {
    if (! installEvent) {
        return false
    }

    installEvent.prompt()
    const { outcome } = await installEvent.userChoice
    installEvent = null

    return outcome === 'accepted'
}

window.addEventListener('beforeinstallprompt', (event) => {
    // Keeping the event is what lets us choose the moment to ask.
    event.preventDefault()
    installEvent = event
    window.dispatchEvent(new CustomEvent('sanabel:installable'))
})

window.addEventListener('appinstalled', () => {
    installEvent = null
    window.dispatchEvent(new CustomEvent('sanabel:installed'))
})

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/field-sw.js').catch(() => {
            // Without a service worker the form still works; only the shell is not cached.
        })
    })
}

window.SanabelField = {
    queueVisit, pendingVisits, sync, watchConnection,
    isStandalone, isIos, promptInstall,
    // T-348 — the family queue, defined below.
    queueFamily, pendingFamilies, unsentFamilies, daysLeft, sweep, wipeDevice, DeviceFull,
}

window.Alpine = Alpine
Alpine.start()

/*
 | T-348 — the family queue.
 |
 | Sealed with the same key the visits use and for the same reason: a
 | telephone carried into a village is lost far more easily than a server is
 | breached, and this store holds names, national numbers and addresses rather
 | than a line of notes.
 |
 | The three numbers below are the association's answers of 3 December, and
 | each one is decided by the server rather than invented here: twenty-five
 | unsent families with a warning at twenty, a file forgotten seven days after
 | it was written if it was never sent, and everything forgotten the moment the
 | delegate signs out.
 */

/** How many unsent families are on this device. */
export async function unsentFamilies() {
    const db = await openDb()
    const all = await promisify(tx(db, 'readonly', FAMILIES).getAll())

    return all.filter((record) => record.synced === 0).length
}

/**
 * Writes a family to the device, or refuses when it is full.
 *
 * Refusing is the honest answer: the browser's own store is small and shared,
 * and letting a delegate fill in a twenty-sixth file that cannot be written
 * wastes a visit to a house.
 */
export async function queueFamily(family, limits) {
    const room = limits?.unsent_families ?? 25

    if (! family.client_uuid && await unsentFamilies() >= room) {
        throw new DeviceFull(room)
    }

    const db = await openDb()
    const body = { ...family, client_uuid: family.client_uuid || crypto.randomUUID() }
    const { iv, sealed } = await seal(db, body)

    const existing = await promisify(tx(db, 'readonly', FAMILIES).get(body.client_uuid))

    await promisify(tx(db, 'readwrite', FAMILIES).put({
        client_uuid: body.client_uuid,
        synced: 0,
        // Kept from the first save: the seven days are counted from when the
        // delegate started the file, not from the last time they touched it.
        queued_at: existing?.queued_at || new Date().toISOString(),
        saved_at: new Date().toISOString(),
        // In the clear so the list can be drawn without unsealing every file,
        // and because a step number says nothing about anybody.
        reached_step: family.reached_step ?? 1,
        iv,
        sealed,
    }))

    return body
}

/** The families waiting to be sent, oldest first. */
export async function pendingFamilies() {
    const db = await openDb()
    const all = await promisify(tx(db, 'readonly', FAMILIES).getAll())

    const waiting = all
        .filter((record) => record.synced === 0)
        .sort((a, b) => a.queued_at.localeCompare(b.queued_at))

    return Promise.all(waiting.map(async (record) => ({
        ...await unseal(db, record),
        client_uuid: record.client_uuid,
        queued_at: record.queued_at,
        saved_at: record.saved_at,
        reached_step: record.reached_step,
    })))
}

/**
 * How many days a file has left before the device forgets it.
 *
 * Shown on the list from the fourth day, so the seven days end in a warning
 * the delegate read rather than in work that disappeared overnight.
 */
export function daysLeft(queuedAt, limits) {
    const keep = limits?.keep_unsent_days ?? 7
    const age = (Date.now() - Date.parse(queuedAt)) / 86400000

    return Math.max(0, Math.ceil(keep - age))
}

/**
 * Forgets what has been sent, and what was never sent and has run out of days.
 *
 * Run on every start and after every sync. A sent file is gone from the
 * device the moment the server has it, which is the first of the association's
 * rules and the one that matters most for a telephone that goes missing.
 */
export async function sweep(limits) {
    const db = await openDb()
    const keep = limits?.keep_unsent_days ?? 7
    const all = await promisify(tx(db, 'readonly', FAMILIES).getAll())
    const store = tx(db, 'readwrite', FAMILIES)
    let forgotten = 0

    for (const record of all) {
        const expired = record.synced === 0 && daysLeft(record.queued_at, { keep_unsent_days: keep }) === 0

        if (record.synced === 1 || expired) {
            store.delete(record.client_uuid)
            forgotten++
        }
    }

    return forgotten
}

/**
 * Everything, now: both queues and the key that opens them.
 *
 * Called when the delegate signs out. Dropping the key alone would leave
 * sealed bytes nobody can read, which is close to enough; dropping the
 * records as well is the thing that can be explained to a family.
 */
export async function wipeDevice() {
    const db = await openDb()

    await Promise.all([
        promisify(tx(db, 'readwrite', FAMILIES).clear()),
        promisify(tx(db, 'readwrite', STORE).clear()),
        promisify(tx(db, 'readwrite', KEYS).clear()),
    ])
}
