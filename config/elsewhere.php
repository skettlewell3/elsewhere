<?php

return [

    'registration_recovery_enabled' => env('REGISTRATION_RECOVERY_ENABLED', false),

    'regions' => [

        'elsewhere.uk.com' => [
            'country' => 'GB',
            'language' => 'en',
            'map' => [
                'bounds' => [
                    [-8.5, 49.8],
                    [2.0, 59.0],
                ],
            ],
        ],

        'elsewhere.es.com' => [
            'country' => 'ES',
            'language' => 'es',
            'map' => [
                'bounds' => [
                    [-9.5, 35.5],
                    [3.5, 44.5],
                ],
            ],
        ],

        'elsewhere.fr.com' => [
            'country' => 'FR',
            'language' => 'fr',
            'map' => [
                'bounds' => [
                    [-5.5, 41.0],
                    [9.5, 51.5],
                ],
            ],
        ],

    ],

];