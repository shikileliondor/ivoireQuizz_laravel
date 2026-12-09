<?php

namespace App\Models;

use App\Enums\LeagueDivision;
use App\Support\PublicImage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Carte de la Collection, rangée dans un album (ALBUMS, par type). Sans règle (unlock_rule null), elle se gagne au hasard en
 * Campagne ou dans un coffre ; avec une règle de Ligue, seulement par cette règle (App\Services\Game\CollectionService).
 */
class Collectible extends Model
{
    use HasFactory, SoftDeletes;

    /** Monter pour la première fois dans unlock_division. */
    public const RULE_LEAGUE_DIVISION = 'league_division';

    /** Finir 1er de son groupe en unlock_division. */
    public const RULE_LEAGUE_GROUP_WINNER = 'league_group_winner';

    /** unlock_target bonnes réponses en Ligue dans la catégorie unlock_category_id. */
    public const RULE_LEAGUE_CATEGORY = 'league_category';

    public const RULES = [self::RULE_LEAGUE_DIVISION, self::RULE_LEAGUE_GROUP_WINNER, self::RULE_LEAGUE_CATEGORY];

    /** Albums de la Collection : type de carte => nom montré au joueur. */
    public const ALBUMS = [
        'personality' => 'Grandes figures',
        'monument' => 'Lieux et monuments',
        'tradition' => 'Traditions et saveurs',
    ];

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
        'unlock_division' => LeagueDivision::class,
        'unlock_target' => 'integer',
    ];

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function unlockCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'unlock_category_id');
    }

    public function userCollectibles(): HasMany
    {
        return $this->hasMany(UserCollectible::class);
    }

    public function imageUrl(): ?string
    {
        return PublicImage::url($this->image);
    }

    /** Comment obtenir la carte, montré au joueur même tant qu'elle est verrouillée. */
    public function howToUnlock(): string
    {
        return match ($this->unlock_rule) {
            self::RULE_LEAGUE_DIVISION => 'Monte en '.$this->unlock_division?->label().' en Ligue.',
            self::RULE_LEAGUE_GROUP_WINNER => 'Finis 1er de ton groupe en '.$this->unlock_division?->label().' en Ligue.',
            self::RULE_LEAGUE_CATEGORY => 'Réponds juste à '.$this->unlock_target.' questions '.($this->unlockCategory?->name ?? '').' en Ligue.',
            default => GameplaySetting::campaignEnabled() ? 'Gagne des étapes de la Campagne.' : 'Bientôt disponible.',
        };
    }
}
