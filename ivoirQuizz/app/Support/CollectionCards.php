<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Collectible;
use Illuminate\Support\Arr;

/**
 * Cartes de la Collection (database/data/collection_cards.php). Crée celles qui manquent, mais jamais une carte
 * supprimée dans l'admin ; sur les cartes en base, ne remplit que les champs vides : ce qui a été changé dans
 * l'admin n'est jamais écrasé.
 */
final class CollectionCards
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return require database_path('data/collection_cards.php');
    }

    /** @param  bool  $create  false : textes et règles des cartes déjà en base seulement. */
    public static function apply(bool $create = true): void
    {
        $categories = Category::query()->pluck('id', 'slug');
        foreach (self::all() as $slug => $content) {
            $card = Collectible::withTrashed()->where('slug', $slug)->first();
            if (! $card && $create) {
                $card = Collectible::query()->create(['slug' => $slug, 'is_active' => true] + Arr::only($content, ['type', 'name', 'rarity']));
            }
            if (! $card || $card->trashed()) {
                continue;
            }
            $fill = [];
            foreach (['description', 'fun_fact'] as $field) {
                if (blank($card->{$field}) && filled($content[$field] ?? null)) {
                    $fill[$field] = $content[$field];
                }
            }
            $categoryId = isset($content['category']) ? ($categories[$content['category']] ?? null) : null;
            // Règle entière ou rien : sans sa catégorie, la carte reste sans règle (réglable dans l'admin).
            if ($card->unlock_rule === null && isset($content['unlock_rule'])
                && ($content['unlock_rule'] !== Collectible::RULE_LEAGUE_CATEGORY || $categoryId !== null)) {
                $fill += Arr::only($content, ['unlock_rule', 'unlock_division', 'unlock_target']) + ['unlock_category_id' => $categoryId];
            }
            if ($fill !== []) {
                $card->update($fill);
            }
        }
    }
}
