<?php

return [
    'defaults' => [
        'hint_enabled' => true,
        'hint_cost' => 30,
        'skip_enabled' => true,
        'skip_cost' => 50,
        'chrono_seconds' => 10,
        'chrono_questions' => 10,
        'chrono_pause_on_hint' => true,
        'chrono_hint_pause_seconds' => 5,
        'coins_per_correct' => 1,
        'perfect_game_coins' => 20,
        'quick_win_coins' => 20,
        'challenge_win_coins' => 50,
        'win_coins_daily_limit' => 20,
        'daily_quiz_coins' => 30,
        'streak_coins_per_day' => 10,
        'streak_coins_max' => 70,
        'level_up_coins' => 50,
        'welcome_coins' => 300,
    ],

    // Affichage dans l'app, lu par GET /api/v1/app-config. Volontairement hors de « defaults » :
    // ceux-là sont copiés dans chaque partie (gameplay_config) et renvoyés avec elle.
    'app' => [
        'campaign_enabled' => true,
    ],
];
