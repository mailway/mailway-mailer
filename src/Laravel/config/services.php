<?php

// Merged under config('services.mailway') by MailwayServiceProvider. A value
// the application sets in config/services.php wins.
return [
    'key' => env('MAILWAY_API_KEY'),
    'webhook_secret' => env('MAILWAY_WEBHOOK_SECRET'),
];
