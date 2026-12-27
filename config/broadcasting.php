<?php

/*
| The live line for messages and calls (ChatSignal): Laravel Reverb, a WebSocket server on our own machine. Host, port and
| scheme are where the website's PHP reaches it (this machine); browsers reach it through the web server (humiq.chat.line).
| Short waits: a stopped live line must not hold up a message.
*/
return [
    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID', 'humiq'),
            'options' => [
                'host' => env('REVERB_HOST', '127.0.0.1'),
                'port' => env('REVERB_PORT', 8080),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
            ],
            'client_options' => ['connect_timeout' => 1, 'timeout' => 2],
        ],
        'log' => ['driver' => 'log'],
        'null' => ['driver' => 'null'],
    ],
];
