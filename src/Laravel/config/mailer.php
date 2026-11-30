<?php

// Merged under config('mail.mailers.mailway') by MailwayServiceProvider, so
// MAIL_MAILER=mailway works without editing config/mail.php. A mailer the
// application defines under that name wins.
return [
    'transport' => 'mailway',
];
