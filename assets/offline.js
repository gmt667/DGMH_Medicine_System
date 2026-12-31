// Dispensing while the network is down. Entries wait on this device and are
// sent once when the server can be reached again.
'use strict';

const app = document.getElementById('offline-app');
const store = window.dgmhStore;
const form = document.getElementById('entry');
const $ = id => document.getElementById(id);
let copy = null;   // local stock, patients and open prescriptions
let chosen = null; // the patient for this entry

function newRef() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = b[6] & 15 | 64; b[8] = b[8] & 63 | 128;
    return [...b].map((x, i) => ([4, 6, 8, 10].includes(i) ? '-' : '') + x.toString(16).padStart(2, '0')).join('');
}

function say(text, kind = 'info') {
    const box = $('say');
    box.className = 'message ' + kind;
    box.textContent = text;
    box.hidden = !text;
}

function element(tag, text, className) {
    const el = document.createElement(tag);
    if (text !== undefined) el.textContent = text;
    if (className) el.className = className;
    return el;
}

function today() {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

// First Expiry, First Out, using the stock copy on this device.
function plan(medicine, quantity) {
    const parts = [];
    let left = quantity;
    copy.batches
        .filter(b => b.medicine === medicine && b.balance > 0 && b.expiry > today())
        .sort((a, b) => a.expiry < b.expiry ? -1 : a.expiry > b.expiry ? 1 : a.id - b.id)
        .forEach(b => {
            const take = Math.min(b.balance, left);
            if (take > 0) { parts.push({ batch: b.id, number: b.number, expiry: b.expiry, quantity: take }); left -= take; }
        });
    return { parts, short: left };
}

function medicineName(id) {
    const found = copy.medicines.find(m => m.id === id);
    return found ? found.name : 'Unknown medicine';
}

async function start() {
    copy = await store.usableCopy();
    await send();
    try {
        copy = await store.refresh(copy ? copy.user : '', true) || copy;
        online(true);
    } catch (error) {
        online(false);
    }
    if (!copy) {
        say('This device has no local copy. Connect to the network, sign in and open this page once before going offline.', 'bad');
        form.hidden = true;
        await showQueue();
        return;
    }
    form.hidden = false;
    $('copy-time').textContent = `Signed-in user: ${copy.name}, ${copy.location_name}. Stock copied ${new Date(copy.saved).toLocaleString('en-GB')}.`;
    const list = $('medicine-list');
    list.replaceChildren(new Option('Choose', ''), ...copy.medicines.map(m => new Option(`${m.name} (${m.unit})`, m.id)));
    await showQueue();
}

function online(yes) {
    $('state').textContent = yes ? 'Connected to the server' : 'Working offline';
    $('state').className = 'badge ' + (yes ? 'good' : 'wait');
}

// ------------------------------------------------------------ patient choice

$('find').addEventListener('input', () => {
    const text = $('find').value.trim().toLowerCase();
    const found = text.length < 2 ? [] : copy.patients.filter(p => `${p.number} ${p.name}`.toLowerCase().includes(text)).slice(0, 8);
    $('found').replaceChildren(...found.map(p => {
        const button = element('button', `${p.number || 'New, not sent yet'}, ${p.name}, ${p.sex === 'F' ? 'female' : 'male'}, born ${p.birth_year}`, 'second');
        button.type = 'button';
        button.addEventListener('click', () => choose(p));
        return button;
    }));
    if (text.length >= 2 && !found.length) $('found').append(element('p', 'No patient found on this device. Register the patient below.'));
});

$('new-patient').addEventListener('click', () => {
    const name = $('p-name').value.trim().replace(/\s+/g, ' ');
    const sex = $('p-sex').value;
    const year = Number($('p-year').value);
    if (!name || !sex || !(year >= 1900 && year <= new Date().getFullYear())) {
        say('Enter the name, sex and a valid year of birth.', 'bad');
        return;
    }
    choose({ ref: newRef(), name, sex, birth_year: year });
});

function choose(patient) {
    chosen = patient;
    say('');
    $('who').textContent = `${patient.number || 'New patient'}: ${patient.name}`;
    $('step-patient').hidden = true;
    $('step-medicine').hidden = false;
    $('items').replaceChildren();
    const open = patient.id ? copy.prescriptions.filter(p => p.patient === patient.id && p.lines.some(l => l.owed > 0)) : [];
    $('rx').replaceChildren(new Option('New prescription', ''), ...open.map(p => new Option(`${p.number}, medicine still owed`, p.id)));
    if (open.length) $('rx').value = open[0].id;
    changePrescription();
}

$('rx').addEventListener('change', changePrescription);
function changePrescription() {
    $('items').replaceChildren();
    const rx = copy.prescriptions.find(p => p.id === Number($('rx').value));
    $('add-box').hidden = Boolean(rx);
    $('prescriber-box').hidden = Boolean(rx);
    $('prescriber').required = !rx;
    if (rx) rx.lines.filter(l => l.owed > 0).forEach(l => addItem(l.medicine, l.owed, true));
}

// ---------------------------------------------------------- medicines to give

$('add').addEventListener('click', () => {
    const medicine = Number($('medicine-list').value);
    const quantity = Number($('amount').value);
    if (!medicine || !Number.isInteger(quantity) || quantity < 1) { say('Choose a medicine and enter a whole number.', 'bad'); return; }
    if ([...$('items').children].some(row => Number(row.dataset.medicine) === medicine)) { say('This medicine is already on the list.', 'bad'); return; }
    say('');
    addItem(medicine, quantity, false);
    $('medicine-list').value = ''; $('amount').value = '';
});

function addItem(medicine, prescribed, fixed) {
    const { parts, short } = plan(medicine, prescribed);
    const row = element('div', undefined, 'box');
    row.dataset.medicine = medicine;
    row.dataset.prescribed = prescribed;
    row.dataset.parts = JSON.stringify(parts);
    row.append(element('strong', `${medicineName(medicine)}: ${prescribed} ${fixed ? 'still owed' : 'prescribed'}`));
    if (!parts.length) row.append(element('p', 'No usable stock here. The shortage will be recorded.', 'strong'));
    parts.forEach(p => row.append(element('p', `Give ${p.quantity} from batch ${p.number}, expires ${p.expiry.split('-').reverse().join('/')}`)));
    if (short && parts.length) row.append(element('p', `${short} will still be owed.`, 'strong'));
    if (!fixed) {
        const remove = element('button', 'Remove', 'link');
        remove.type = 'button';
        remove.addEventListener('click', () => row.remove());
        row.append(remove);
    }
    $('items').append(row);
}

$('cancel').addEventListener('click', reset);
function reset() {
    chosen = null;
    form.reset();
    $('found').replaceChildren();
    $('step-patient').hidden = false;
    $('step-medicine').hidden = true;
    $('guardian').hidden = true;
}

form.addEventListener('submit', async event => {
    event.preventDefault();
    const rows = [...$('items').children];
    if (!chosen || !rows.length) { say('Add at least one medicine.', 'bad'); return; }
    const button = $('confirm');
    button.disabled = true;
    const entry = {
        ref: newRef(), user: copy.user, location: copy.location, captured_at: new Date().toISOString(),
        patient: chosen.id ? { id: chosen.id } : { ref: chosen.ref, name: chosen.name, sex: chosen.sex, birth_year: chosen.birth_year },
        patient_label: `${chosen.number || 'New patient'} ${chosen.name}`,
        prescription: Number($('rx').value) || null, prescriber: $('prescriber').value.trim(),
        items: rows.map(row => ({
            medicine: Number(row.dataset.medicine), prescribed: Number(row.dataset.prescribed), name: medicineName(Number(row.dataset.medicine)),
            batches: JSON.parse(row.dataset.parts).map(p => ({ batch: p.batch, quantity: p.quantity })),
        })),
        collected_by: $('collected').value, guardian_name: $('guardian-name').value.trim(),
        label_checked: $('label-checked').checked, instructions_given: $('told').checked,
    };
    try {
        await store.save(entry);
        // Reduce the local copy so the next patient sees the right stock.
        entry.items.forEach(item => item.batches.forEach(part => { copy.batches.find(b => b.id === part.batch).balance -= part.quantity; }));
        const rx = copy.prescriptions.find(p => p.id === entry.prescription);
        if (rx) entry.items.forEach(item => {
            const line = rx.lines.find(l => l.medicine === item.medicine);
            line.owed -= item.batches.reduce((sum, b) => sum + b.quantity, 0);
        });
        if (!chosen.id && !copy.patients.some(p => p.ref === chosen.ref)) copy.patients.push(chosen);
        await store.setCopy(copy);
        reset();
        say('Saved on this device. You can hand over the medicine.', 'good');
        window.scrollTo(0, 0);
    } catch (error) {
        say('This device could not save the entry. Use the paper form.', 'bad');
    }
    button.disabled = false;
    await send();
    await showQueue();
});

// ------------------------------------------------------------ sending entries

async function send() {
    const result = await store.send();
    if (result === 'signin') say('Sign in again to send the saved entries.', 'warn');
    if (result === 'offline') online(false);
}

async function showQueue() {
    const waiting = await store.queue();
    $('count').textContent = waiting.length;
    $('queue').replaceChildren(...waiting.map(entry => {
        const mine = copy && entry.user === copy.user;
        const text = mine
            ? `${new Date(entry.captured_at).toLocaleString('en-GB')}: ${entry.patient_label}. ${entry.items.map(i => `${i.batches.reduce((s, b) => s + b.quantity, 0)} ${i.name}`).join(', ')}.`
            : `${new Date(entry.captured_at).toLocaleString('en-GB')}: one entry by ${entry.user}. That person must sign in to send it.`;
        const item = element('li', text);
        if (entry.problem) item.append(element('p', `Not accepted: ${entry.problem}`, 'strong'));
        return item;
    }));
}

$('send').addEventListener('click', async () => {
    say('');
    await start();
    const left = (await store.queue()).length;
    if (!left) say('Everything has been sent.', 'good');
});
window.addEventListener('online', start);
setInterval(async () => {
    const before = (await store.queue()).length;
    if (!before) return;
    await send();
    if ((await store.queue()).length !== before) await showQueue();
}, 30000);

if (app) start();
