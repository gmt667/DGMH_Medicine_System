<?php
// Settings. These values match a new XAMPP installation.
// Before real use, create a MySQL user with a password and enter it here.

const APP_NAME = 'DGMH Medicine System';

define('DB_HOST', getenv('DGMH_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DGMH_DB_PORT') ?: '3306');
define('DB_NAME', getenv('DGMH_DB_NAME') ?: 'dgmh_medicine');
define('DB_USER', getenv('DGMH_DB_USER') ?: 'root');
define('DB_PASS', getenv('DGMH_DB_PASS') ?: '');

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
