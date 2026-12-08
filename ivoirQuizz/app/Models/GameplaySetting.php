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
     * Réglages d'une section de config/gameplay.php hors « defaults » (ex. « league »), en une requête,
     * chacun typé comme sa valeur par défaut.
     */
    public static function section(string $section): array
    {
        $defaults = config("gameplay.{$section}", []);
        $stored = static::query()->whereIn('key', array_keys($defaults))->pluck('value', 'key');

        return collect($defaults)->map(function ($default, string $key) use ($stored) {
            $value = $stored[$key] ?? null;
            if ($value === null) return $default;
            if (is_bool($default)) return filter_var($value, FILTER_VALIDATE_BOOL);
            if (is_int($default)) return (int) $value;
            return $value;
        })->all();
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
