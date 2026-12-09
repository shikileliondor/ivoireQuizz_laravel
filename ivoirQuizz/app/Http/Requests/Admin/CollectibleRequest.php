<?php

namespace App\Http\Requests\Admin;

use App\Enums\LeagueDivision;
use App\Models\Collectible;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CollectibleRequest extends FormRequest
{
    public const TYPES = ['personality', 'monument', 'tradition'];

    public const RARITIES = ['common', 'rare', 'epic', 'legendary'];

    /** Règles de déblocage proposées dans le formulaire ; vide = Campagne et coffres, au hasard. */
    public const RULE_LABELS = [
        Collectible::RULE_LEAGUE_CATEGORY => 'Ligue : bonnes réponses dans une catégorie',
        Collectible::RULE_LEAGUE_DIVISION => 'Ligue : monter dans une division',
        Collectible::RULE_LEAGUE_GROUP_WINNER => 'Ligue : finir 1er de son groupe dans une division',
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'slug' => Str::slug($this->input('slug') ?: $this->input('name', '')),
            'is_active' => $this->boolean('is_active'),
        ]);
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(self::TYPES)],
            'name' => ['required', 'string', 'max:191'],
            'slug' => ['required', 'string', 'max:191', Rule::unique('collectibles')->ignore($this->route('collectible'))],
            'description' => ['nullable', 'string', 'max:2000'],
            'fun_fact' => ['nullable', 'string', 'max:1000'],
            'unlock_rule' => ['nullable', Rule::in(Collectible::RULES)],
            'unlock_division' => ['nullable', 'required_if:unlock_rule,'.Collectible::RULE_LEAGUE_DIVISION.','.Collectible::RULE_LEAGUE_GROUP_WINNER, Rule::enum(LeagueDivision::class)],
            'unlock_category_id' => ['nullable', 'required_if:unlock_rule,'.Collectible::RULE_LEAGUE_CATEGORY, 'integer', 'exists:categories,id'],
            'unlock_target' => ['nullable', 'required_if:unlock_rule,'.Collectible::RULE_LEAGUE_CATEGORY, 'integer', 'between:1,1000'],
            'rarity' => ['required', Rule::in(self::RARITIES)],
            'region_id' => ['nullable', 'integer', 'exists:regions,id'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'is_active' => ['boolean'],
            'image' => ['nullable', 'image', 'max:2048'],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nom', 'rarity' => 'rareté', 'region_id' => 'région', 'city_id' => 'ville', 'fun_fact' => '« Le savais-tu ? »',
            'unlock_rule' => 'déblocage', 'unlock_division' => 'division', 'unlock_category_id' => 'catégorie', 'unlock_target' => 'bonnes réponses',
        ];
    }

    /** Champs de la règle sans rapport avec la règle choisie : vidés. */
    public function validated($key = null, $default = null)
    {
        $data = parent::validated($key, $default);
        if ($key !== null || ! is_array($data)) {
            return $data;
        }
        $rule = $data['unlock_rule'] ?? null;
        if ($rule !== Collectible::RULE_LEAGUE_DIVISION && $rule !== Collectible::RULE_LEAGUE_GROUP_WINNER) {
            $data['unlock_division'] = null;
        }
        if ($rule !== Collectible::RULE_LEAGUE_CATEGORY) {
            $data['unlock_category_id'] = null;
            $data['unlock_target'] = null;
        }

        return $data;
    }
}
