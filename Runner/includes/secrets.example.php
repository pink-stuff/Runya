<?php
/**
 * Copy this file to secrets.php (same folder) and fill in the real values.
 * secrets.php is ignored by git; this example file is safe to commit.
 */

// Gmail that sends the "confirm your email" links: turn on 2-Step Verification, then create an App Password
// at https://myaccount.google.com/apppasswords (16 letters, spaces are fine). Not the normal Gmail password.
define('MAIL_USERNAME',     'your.gmail.address@gmail.com');
define('MAIL_APP_PASSWORD', 'xxxx xxxx xxxx xxxx');

// Public address of the Runner folder. Leave out on localhost; set it once the site is online.
// define('RUNYA_SITE_URL', 'https://yourdomain.com/Runner');

// Google "Continue with Google": https://console.cloud.google.com/apis/credentials
// define('GOOGLE_CLIENT_ID',     'xxxx.apps.googleusercontent.com');
// define('GOOGLE_CLIENT_SECRET', 'xxxx');
