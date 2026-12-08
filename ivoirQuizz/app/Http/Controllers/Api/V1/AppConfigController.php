<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\GameplaySetting;
use Illuminate\Http\JsonResponse;

class AppConfigController extends Controller
{
    use ApiResponse;

    /**
     * Public, sans jeton : l'app le lit au démarrage et à chaque ouverture de l'accueil.
     * Lu en base à chaque appel, sans cache : un changement dans l'admin compte dès l'appel suivant.
     * Format lu tel quel par l'app : ne renommer ni déplacer aucun champ.
     */
    public function show(): JsonResponse
    {
        return $this->success("Configuration de l'application", [
            'campaign_enabled' => GameplaySetting::campaignEnabled(),
            'league_enabled' => (bool) GameplaySetting::section('league')['league_enabled'],
        ]);
    }
}
