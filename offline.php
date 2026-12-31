<?php
// Dispensing page that also works without a network. It holds no patient
// details itself; the browser fills it from the copy on this device.
require __DIR__ . '/includes/web.php';
$user = page_user();
if (!can_dispense($user)) {
    stop(403, 'You cannot open this page', 'Your role or location does not include dispensing.');
}
header('Cache-Control: no-cache');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Offline dispensing | <?= APP_NAME ?></title>
<link rel="stylesheet" href="assets/style.css">
<script src="assets/store.js" defer></script><script src="assets/app.js" defer></script><script src="assets/offline.js" defer></script>
</head>
<body>
<header><strong><?= APP_NAME ?></strong><span class="who"><a href="index.php">Back to the main system</a></span></header>
<main id="offline-app" class="wide">
<?php if (DEMO_SITE): ?><div class="message warn"><strong>Demonstration only.</strong> Every patient here is invented. Do not enter real patients.</div><?php endif ?>
<h1>Offline dispensing</h1>
<p><span id="state" class="badge">Checking the connection</span> <span id="copy-time"></span></p>
<p class="note">Use this page when the network is down. Entries stay on this device until they are sent.</p>
<div id="say" class="message" role="status" hidden></div>
<form id="entry" hidden>
    <section id="step-patient">
        <h2>1. Choose the patient</h2>
        <div class="field"><label for="find">Patient number or name</label><input id="find" autocomplete="off"></div>
        <div id="found" class="actions"></div>
        <details><summary>Register a new patient</summary>
            <div class="grid">
                <div class="field"><label for="p-name">Name</label><input id="p-name" maxlength="120" autocomplete="off"></div>
                <div class="field"><label for="p-sex">Sex</label><select id="p-sex"><option value="">Choose</option><option value="F">Female</option><option value="M">Male</option></select></div>
                <div class="field"><label for="p-year">Year of birth</label><input id="p-year" type="number" min="1900"></div>
            </div>
            <div class="actions"><button type="button" id="new-patient">Use this patient</button></div>
        </details>
    </section>
    <section id="step-medicine" hidden>
        <h2>2. Medicine for <span id="who"></span></h2>
        <div class="grid">
            <div class="field"><label for="rx">Prescription</label><select id="rx"></select></div>
            <div class="field" id="prescriber-box"><label for="prescriber">Prescriber</label><input id="prescriber" maxlength="100"></div>
        </div>
        <div class="row" id="add-box">
            <label>Medicine<select id="medicine-list"></select></label>
            <label class="small">Prescribed<input id="amount" type="number" min="1" inputmode="numeric"></label>
            <button type="button" id="add" class="second">Add</button>
        </div>
        <div id="items"></div>
        <h2>3. Check and hand over</h2>
        <div class="grid">
            <div class="field"><label for="collected">Collected by</label><select id="collected" name="collected_by" required><option value="">Choose</option><option value="PATIENT">Patient</option><option value="GUARDIAN">Parent or guardian</option><option value="WARD">Given on the ward</option></select></div>
            <div class="field" id="guardian" hidden><label for="guardian-name">Guardian's name</label><input id="guardian-name" maxlength="100"></div>
        </div>
        <label class="check"><input type="checkbox" id="label-checked" required>I checked the patient, medicine, strength, quantity and label</label>
        <label class="check"><input type="checkbox" id="told" required>I gave the instructions</label>
        <div class="actions"><button id="confirm">Save and hand over</button><button type="button" class="second" id="cancel">Start again</button></div>
    </section>
</form>
<h2>Entries waiting on this device: <span id="count">0</span></h2>
<ul id="queue"></ul>
<div class="actions"><button type="button" class="second" id="send">Send now</button></div>
</main>
</body>
</html>
