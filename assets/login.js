// The sign-in page removes the patient copy from this device. Entries that
// have not been sent are kept.
'use strict';
(async () => {
    await window.dgmhStore.clearCopy();
    const waiting = (await window.dgmhStore.queue()).length;
    if (waiting) {
        const box = document.getElementById('waiting');
        box.textContent = `${waiting} offline ${waiting === 1 ? 'entry is' : 'entries are'} waiting on this device. Sign in to send.`;
        box.hidden = false;
        document.getElementById('next').value = 'offline.php';
    }
})().catch(() => {});
