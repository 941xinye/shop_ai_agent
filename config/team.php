<?php

return [
    'media_font' => env('TEAM_MEDIA_FONT'),
    'ffmpeg' => env('TEAM_FFMPEG', 'ffmpeg'),
    'ads' => ['minimum_clicks' => 30, 'minimum_ctr' => 0.01, 'scale_margin' => 1.2],
    'wordpress' => [
        'store' => env('TEAM_WP_STORE'),
        'user' => env('TEAM_WP_USER'),
        'password' => env('TEAM_WP_APP_PASSWORD'),
    ],
    'queue' => env('TEAM_QUEUE', 'team'),
    'planning' => env('TEAM_PLANNING', true),
    'cards' => env('TEAM_CARDS', true),
    'model_rates' => json_decode((string) env('TEAM_MODEL_RATES', '{}'), true) ?: [],
    'agents' => [
        'lead' => ['model' => env('TEAM_LEAD_MODEL')],
        'voc' => ['model' => env('TEAM_VOC_MODEL')],
        'geo' => ['model' => env('TEAM_GEO_MODEL')],
    ],
];
