<?php

namespace App\Domain;

use InvalidArgumentException;

enum ProgressUnit: string
{
    case Episode = 'episode';
    case Chapter = 'chapter';
    case Volume  = 'volume';
    case Page    = 'page';

    public static function fromInput(mixed $value): ?self
    {
        if ($value === null || $value === '' || $value === 'null') {
            return null;
        }
        return self::tryFrom(strtolower(trim((string) $value)))
            ?? throw new InvalidArgumentException("Unknown progress unit '$value'");
    }

    /** Sensible default unit for a category name. */
    public static function defaultFor(?string $categoryName): self
    {
        return MediaType::progressUnit($categoryName);
    }
}
