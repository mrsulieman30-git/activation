<?php

return [
    // Ed25519 secret key (hex). Never commit a real value.
    'private_key' => env('ED25519_PRIVATE_KEY', ''),

    // How long an installed app may run without reaching this server.
    'lease_days' => (int) env('LICENSE_LEASE_DAYS', 30),
];
