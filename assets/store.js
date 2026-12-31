// Storage on this device (IndexedDB): a copy of local stock and patients, and
// a queue of dispensing entries that have not reached the server.
'use strict';

window.dgmhStore = (() => {
    const HOURS = 12; // The patient copy is deleted after this long.

    function open() {
        return new Promise((resolve, reject) => {
            const request = indexedDB.open('dgmh', 1);
            request.onupgradeneeded = () => {
                request.result.createObjectStore('copy');
                request.result.createObjectStore('queue', { keyPath: 'ref' });
            };
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
    }

    async function run(store, mode, work) {
        const db = await open();
        try {
            return await new Promise((resolve, reject) => {
                const tx = db.transaction(store, mode);
                const request = work(tx.objectStore(store));
                // Wait for the whole transaction, so the entry is really saved.
                tx.oncomplete = () => resolve(request.result);
                tx.onerror = tx.onabort = () => reject(tx.error);
            });
        } finally {
            db.close();
        }
    }

    const getCopy = () => run('copy', 'readonly', s => s.get('local'));
    const setCopy = data => run('copy', 'readwrite', s => s.put(data, 'local'));
    const clearCopy = () => run('copy', 'readwrite', s => s.delete('local'));
    const queue = () => run('queue', 'readonly', s => s.getAll());
    const save = entry => run('queue', 'readwrite', s => s.put(entry));
    const remove = ref => run('queue', 'readwrite', s => s.delete(ref));

    async function usableCopy() {
        const copy = await getCopy();
        if (copy && Date.now() - copy.saved > HOURS * 3600000) {
            await clearCopy();
            return null;
        }
        return copy || null;
    }

    // Get a new copy, unless entries still wait: the copy already counts them.
    async function refresh(username, force = false) {
        const copy = await usableCopy();
        if (copy && username && copy.user !== username) await clearCopy();
        else if (copy && !force && Date.now() - copy.saved < 300000) return copy;
        // Entries the server refused do not count: a pharmacist handles those.
        if ((await queue()).some(e => !e.problem && (!username || e.user === username))) return copy;
        const response = await fetch('api/snapshot.php', { cache: 'no-store' });
        if (!response.ok) throw new Error('The server refused the request.');
        const data = await response.json();
        data.saved = Date.now();
        await setCopy(data);
        return data;
    }

    // Send waiting entries, oldest first. The result is 'sent', 'signin' or 'offline'.
    let sending = false;
    async function send() {
        const waiting = await queue();
        if (sending || !waiting.length) return 'sent';
        sending = true;
        try {
            const check = await fetch('api/sync.php', { cache: 'no-store' });
            if (check.status === 401) return 'signin';
            if (!check.ok) return 'offline';
            const { csrf, user } = await check.json();
            waiting.sort((a, b) => a.captured_at < b.captured_at ? -1 : 1);
            for (const entry of waiting.filter(e => e.user === user)) {
                const response = await fetch('api/sync.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: JSON.stringify(entry),
                });
                if (response.status === 401) return 'signin';
                if (!response.ok) return 'offline';
                const result = await response.json();
                if (result.saved) await remove(entry.ref);
                else await save({ ...entry, problem: result.message });
            }
            return 'sent';
        } catch (error) {
            return 'offline';
        } finally {
            sending = false;
        }
    }

    return { send, usableCopy, setCopy, clearCopy, queue, save, remove, refresh };
})();
