<?php

/*
 * Which websites may call this API from the browser.
 * FRONTEND_URL in .env = the React site, e.g. https://rncx.eu
 * Several sites: separate with commas, e.g. https://rncx.eu,https://www.rncx.eu
 */
return [

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_filter(array_map('trim', explode(',', env('FRONTEND_URL', 'http://localhost:3000')))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // Login uses a Bearer token, not cookies
    'supports_credentials' => false,

];
