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
        // Album de la Collection complété : une fois par album et par joueur.
        'collection_album_coins' => 200,
    ],

    // Affichage dans l'app, lu par GET /api/v1/app-config. Volontairement hors de « defaults » :
    // ceux-là sont copiés dans chaque partie (gameplay_config) et renvoyés avec elle.
    'app' => [
        'campaign_enabled' => true,
    ],

    // Mode Ligue, réglé sur la page admin « Ligue ». Clés stockées telles quelles dans gameplay_settings.
    'league' => [
        'league_enabled' => false,
        'league_group_size' => 30,
        'league_promotion_count' => 7,
        'league_relegation_count' => 5,
        'league_questions_per_game' => 10,
        'league_points_per_correct' => 10,
        // Chrono partagé (saisons ouvertes depuis son arrivée) : temps de départ pour toute la partie,
        // secondes ajoutées par bonne réponse, points par seconde restante à la fin.
        'league_start_seconds' => 10,
        'league_bonus_seconds' => 5,
        'league_points_per_second' => 1,
        // Indice (prix et activation : hint_cost et hint_enabled des aides) : pause du chrono pendant la lecture.
        'league_hint_pause_seconds' => 5,
        // Chrono par question : seulement la saison déjà ouverte à l'arrivée du chrono partagé.
        'league_seconds_per_question' => 10,
        'league_speed_bonus_max' => 5,
    ],
];
