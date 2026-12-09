<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Une question d'une partie de Ligue, puis la réponse du joueur (vide tant qu'il n'a pas répondu). */
class WeeklyLeagueAnswer extends Model
{
    protected $guarded = [];

    protected $casts = [
        'is_correct' => 'boolean',
        'time_ms' => 'integer',
        'server_elapsed_ms' => 'integer',
        // Chrono partagé : temps retiré du chrono pour cette question, et chrono restant juste après.
        'charged_ms' => 'integer',
        'remaining_ms' => 'integer',
        // Indice acheté sur cette question : prix payé et pause accordée au chrono (null : pas d'indice).
        'hint_cost' => 'integer',
        'hint_pause_ms' => 'integer',
        'hint_at' => 'datetime',
        'points' => 'integer',
        'answered_at' => 'datetime',
        // Bonne réponse : carte de catégorie qu'elle a fait avancer et bonnes réponses atteintes dans la catégorie.
        'card_progress' => 'integer',
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(WeeklyLeagueGame::class, 'game_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    public function collectible(): BelongsTo
    {
        return $this->belongsTo(Collectible::class);
    }
}
