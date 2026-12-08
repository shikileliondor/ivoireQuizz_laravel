<?php

namespace App\Enums;

/** Divisions du mode Ligue, de la plus basse à la plus haute. La clé est celle que lit l'app. */
enum LeagueDivision: string
{
    case Bronze = 'bronze';
    case Silver = 'silver';
    case Gold = 'gold';
    case Diamond = 'diamond';

    public function label(): string
    {
        return match ($this) {
            self::Bronze => 'Bronze',
            self::Silver => 'Argent',
            self::Gold => 'Or',
            self::Diamond => 'Diamant',
        };
    }

    public function level(): int
    {
        return array_search($this, self::cases(), true) + 1;
    }

    public function isLowest(): bool
    {
        return $this === self::cases()[0];
    }

    public function isHighest(): bool
    {
        return $this === self::cases()[count(self::cases()) - 1];
    }

    /** Division au-dessus ; la plus haute reste où elle est. */
    public function above(): self
    {
        return self::cases()[min($this->level(), count(self::cases()) - 1)];
    }

    /** Division en dessous ; la plus basse reste où elle est. */
    public function below(): self
    {
        return self::cases()[max($this->level() - 2, 0)];
    }

    /** @return array{key: string, name: string, level: int} */
    public function toArray(): array
    {
        return ['key' => $this->value, 'name' => $this->label(), 'level' => $this->level()];
    }
}
