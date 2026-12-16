<?php

return [
    'queue' => env('TEAM_QUEUE', 'team'),
    'planning' => env('TEAM_PLANNING', true),
    'cards' => env('TEAM_CARDS', true),
    'agents' => [
        'lead' => ['model' => env('TEAM_LEAD_MODEL')],
        'voc' => ['model' => env('TEAM_VOC_MODEL')],
        'geo' => ['model' => env('TEAM_GEO_MODEL')],
    ],
];
