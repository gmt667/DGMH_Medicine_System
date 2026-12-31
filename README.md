# DGMH Medicine Stock and Dispensing Management System

This system follows a medicine batch from the supplier to the DGMH main store, then to a ward, the outpatient dispensary or a linked facility, and finally to a patient.

It is written in plain PHP, MySQL, HTML, CSS and JavaScript. It uses no framework and no outside library.

## Set up on Windows with XAMPP

1. Install XAMPP with PHP 8.0 or newer.
2. Put the project in `C:\xampp\htdocs\dgmh`. With Git, run `git clone https://github.com/gmt667/DGMH_Medicine_System.git C:\xampp\htdocs\dgmh`. From a ZIP file, unzip it and rename the folder to `dgmh`.
3. Open the XAMPP Control Panel. Start **Apache** and **MySQL**.
4. Open `http://localhost/dgmh/install.php` in Chrome or Edge.
5. Enter an administrator name and password. For a demonstration, tick **Add demonstration data**.

If your MySQL has a password, enter it in `config.php` first.

## Demonstration accounts

All of these use the password `Demo-dgmh-2026`. They exist only if you added demonstration data.

| Username | Role |
|---|---|
| `pharmacist`, `pharmacist2` | Pharmacist |
| `stores` | Stores officer |
| `dispenser` | Outpatient dispenser |
| `nurse.male`, `nurse.female`, `nurse.paediatric`, `nurse.maternity`, `nurse.eye` | Ward nurse |
| `receiver.mlowe`, `receiver.luwuchi`, `receiver.tchalo`, `receiver.msumbe`, `receiver.zunga` | Facility receiving officer |
| `dispenser.mlowe`, `dispenser.luwuchi`, `dispenser.tchalo`, `dispenser.msumbe`, `dispenser.zunga` | Facility dispenser |
| `manager` | Hospital manager |

## Put it online

You need a host with PHP 8.0 or newer, MariaDB or MySQL with triggers, and HTTPS.

1. Create an empty database and a database user at the host.
2. Copy the project to the web folder.
3. Copy `config.local.example.php` to `config.local.php` on the server and fill it in. Do not put this file on GitHub.
4. Open `https://YOUR-ADDRESS/install.php` and enter your setup key.
5. Sign in as the administrator and read **Safety checks** on the dashboard.

On a host that uses Docker, such as Railway, the `Dockerfile` builds the web server. Set these variables there instead of making `config.local.php`: `DGMH_DB_HOST`, `DGMH_DB_PORT`, `DGMH_DB_NAME`, `DGMH_DB_USER`, `DGMH_DB_PASS`, `DGMH_ONLINE=1`, `DGMH_DEMO_SITE=1` and `DGMH_SETUP_KEY`.

A public copy is for demonstration with invented patients only.

## Run the tests

Open a command window in the `dgmh` folder and run:

    C:\xampp\php\php.exe tests\run_tests.php

The tests use a separate database named `dgmh_test`. They do not touch your data.

## Back up and restore

- **By hand:** sign in as the administrator and open **Backup**.
- **Every day:** use Windows Task Scheduler to run `C:\xampp\php\php.exe C:\xampp\htdocs\dgmh\tools\backup.php D:\backups`. Set the environment variable `DGMH_BACKUP_KEY` to your passphrase first.
- **Restore:** change `DB_NAME` in `config.php` to a new name, then run `C:\xampp\php\php.exe tools\restore.php FILE`.

A lost passphrase cannot be recovered.

## Before any real use

The system has been tested only with invented data. Before real patients are entered, DGMH must approve its use and confirm its duties under the Data Protection Act, 2024. Also:

- Do not add demonstration data to the real database.
- Create a MySQL user with a password and put it in `config.local.php`.
- Install an HTTPS certificate. Without it, passwords cross the network unprotected, and offline dispensing works only on the server computer.
- Lock devices with a password. A device used for offline work keeps names from its own location for up to 12 hours, or until sign-out.
- Confirm the values in `config.php` with the pharmacist.

## Known limits

- It does not check doses, allergies or drug interactions.
- It does not exchange data with OpenLMIS, eHIN or other national systems.
- A false dispensing record can still balance. Managers should check a sample against paper prescriptions.
- Someone with full access to the MySQL server could remove the protection on posted records. Limit that access.
