<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GameplaySetting extends Model
{
    protected $guarded = [];

    public static function valueOf(string $key): mixed
    {
        $default = config("gameplay.defaults.{$key}");
        $value = static::query()->where('key', $key)->value('value');
        if ($value === null) return $default;
        if (is_bool($default)) return filter_var($value, FILTER_VALIDATE_BOOL);
        if (is_int($default)) return (int) $value;
        return $value;
    }

    public static function snapshot(): array
    {
        return collect(config('gameplay.defaults'))->mapWithKeys(fn ($value, $key) => [$key => static::valueOf($key)])->all();
    }

    /**
     * Mode Campagne affiché sur l'accueil de l'app. Ne fait que le masquer : ses routes (parties en
     * cours, parties hors ligne renvoyées plus tard) restent ouvertes pour ne perdre aucune progression.
     */
    public static function campaignEnabled(): bool
    {
        $value = static::query()->where('key', 'campaign_enabled')->value('value');

        return $value === null ? (bool) config('gameplay.app.campaign_enabled', true) : filter_var($value, FILTER_VALIDATE_BOOL);
    }
}
