<?php

return [
    'fake' => (bool) env('PIXELFORGE_FAKE', true),
    'active_label' => env('PIXELFORGE_ACTIVE_LABEL', 'dev'),
    'markup' => (string) env('PIXELFORGE_MARKUP', '1.25'),
    'base_url' => env('PIXELFORGE_BASE_URL', 'https://pixelforge.promptedit.dev'),
    'labels' => [
        'dev' => [
            'key' => env('PIXELFORGE_DEV_KEY'),
            'secret' => env('PIXELFORGE_DEV_SECRET'),
        ],
        'test' => [
            'key' => env('PIXELFORGE_TEST_KEY'),
            'secret' => env('PIXELFORGE_TEST_SECRET'),
        ],
        'prod' => [
            'key' => env('PIXELFORGE_PROD_KEY'),
            'secret' => env('PIXELFORGE_PROD_SECRET'),
        ],
    ],
];
