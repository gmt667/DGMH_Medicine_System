<?php
// Copy this file to config.local.php and fill it in. Git ignores the copy.
// Never put the real file on GitHub.

defined('DB_HOST') || define('DB_HOST', 'mysql-ACCOUNT.alwaysdata.net');
defined('DB_NAME') || define('DB_NAME', 'ACCOUNT_dgmh');
defined('DB_USER') || define('DB_USER', 'ACCOUNT');
defined('DB_PASS') || define('DB_PASS', 'the database password');

defined('ONLINE') || define('ONLINE', true);
defined('DEMO_SITE') || define('DEMO_SITE', true);

// Any long random text. install.php asks for it once.
defined('SETUP_KEY') || define('SETUP_KEY', 'change-this-to-long-random-text');
