// Small helpers for the screens. The system keeps working if this file fails,
// except for adding rows and offline dispensing.
'use strict';

document.addEventListener('click', event => {
    const menu = event.target.closest('.menu');
    if (menu) {
        const open = document.getElementById('nav').classList.toggle('open');
        menu.setAttribute('aria-expanded', open);
    }
    const add = event.target.closest('[data-add]');
    if (add) {
        const rows = add.parentElement.querySelectorAll('.row');
        const copy = rows[rows.length - 1].cloneNode(true);
        copy.querySelectorAll('input, select').forEach(field => { field.value = ''; });
        add.before(copy);
        copy.querySelector('select').focus();
    }
    const remove = event.target.closest('[data-remove]');
    if (remove) {
        const box = remove.closest('[data-rows]');
        if (box.querySelectorAll('.row').length > 1) remove.closest('.row').remove();
        else remove.closest('.row').querySelectorAll('input, select').forEach(field => { field.value = ''; });
    }
    if (event.target.closest('[data-print]')) window.print();
});

document.addEventListener('submit', event => {
    const form = event.target;
    const question = event.submitter && event.submitter.dataset.confirm;
    if (question && !window.confirm(question)) { event.preventDefault(); return; }
    if (form.method === 'post' && !('download' in form.dataset)) {
        // Stop a second click while the first is being saved.
        setTimeout(() => form.querySelectorAll('button').forEach(b => { b.disabled = true; }), 0);
    }
});
window.addEventListener('pageshow', () => document.querySelectorAll('form button:disabled').forEach(b => { b.disabled = false; }));

document.addEventListener('change', event => {
    if (event.target.name === 'collected_by') showGuardian();
    if (event.target.matches('[data-submit]')) event.target.form.submit();
});
function showGuardian() {
    const chosen = document.querySelector('[name=collected_by]');
    const box = document.getElementById('guardian');
    if (!chosen || !box) return;
    const needed = chosen.value === 'GUARDIAN';
    box.hidden = !needed;
    box.querySelector('input').required = needed;
}
showGuardian();

// Show the exact number while the pointer is over a chart.
const tip = document.createElement('div');
tip.id = 'tip';
tip.hidden = true;
document.body.append(tip);
document.addEventListener('pointermove', event => {
    const mark = event.target.closest('[data-tip]');
    tip.hidden = !mark;
    if (!mark) return;
    tip.textContent = mark.dataset.tip;
    tip.style.left = Math.min(event.clientX + 14, window.innerWidth - tip.offsetWidth - 8) + 'px';
    tip.style.top = Math.max(event.clientY - 36, 4) + 'px';
});

// ---- Keep a copy of local stock and patients so dispensing can go on offline.
if ('serviceWorker' in navigator && window.isSecureContext && document.body.dataset.offline) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
    const script = document.createElement('script');
    script.src = 'assets/store.js';
    script.onload = () => window.dgmhStore.send().then(() => window.dgmhStore.refresh(document.body.dataset.offline)).catch(() => {});
    if (!document.getElementById('offline-app')) document.head.append(script);
}
