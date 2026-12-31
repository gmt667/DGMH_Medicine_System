<?php
// Settings. These values match a new XAMPP installation.
// Put passwords and other private settings in config.local.php, which Git
// ignores. Copy config.local.example.php to make it.
// The tests set DGMH_DB_NAME, which must win over every settings file.
if (getenv('DGMH_DB_NAME')) {
    defined('DB_NAME') || define('DB_NAME', getenv('DGMH_DB_NAME'));
}
if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}

const APP_NAME = 'DGMH Medicine System';

defined('DB_HOST') || define('DB_HOST', getenv('DGMH_DB_HOST') ?: '127.0.0.1');
defined('DB_PORT') || define('DB_PORT', getenv('DGMH_DB_PORT') ?: '3306');
defined('DB_NAME') || define('DB_NAME', getenv('DGMH_DB_NAME') ?: 'dgmh_medicine');
defined('DB_USER') || define('DB_USER', getenv('DGMH_DB_USER') ?: 'root');
defined('DB_PASS') || define('DB_PASS', getenv('DGMH_DB_PASS') ?: '');

// Online hosting
defined('ONLINE') || define('ONLINE', getenv('DGMH_ONLINE') === '1');        // true on a public server: forces HTTPS
defined('DEMO_SITE') || define('DEMO_SITE', getenv('DGMH_DEMO_SITE') === '1');  // true shows "demonstration only" on every page
defined('SETUP_KEY') || define('SETUP_KEY', getenv('DGMH_SETUP_KEY') ?: '');     // needed to open install.php on a public server

// Hospital rules. Confirm these with the pharmacist.
const OVERDUE_DAYS = 3;             // a transfer is overdue after this many days
const EXPIRY_WARNING_DAYS = 90;     // warn this long before a batch expires
const CONSUMPTION_DAYS = 90;        // period used to work out monthly consumption
const REPEAT_DAYS = 7;              // ask before entering the same medicine again

// Security
const SESSION_MINUTES = 20;         // sign out after this long without activity
const LOGIN_ATTEMPTS = 5;
const LOCK_MINUTES = 15;
const MIN_PASSWORD = 10;

date_default_timezone_set('Africa/Blantyre');
