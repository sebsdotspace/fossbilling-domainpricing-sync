<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing;

use Box\Mod\Domainpricing\Compat\InformationException;

require_once __DIR__ . '/CoreCompatibility.php';

final class Pricing
{
    public const FIELDS = ['price_registration', 'price_renew', 'price_transfer'];
    public const ENDINGS = ['cent', '00', '50', '95', '99'];
    public const TYPES = ['margin', 'percent', 'fixed'];

    public static function validateRule(string $type, float $markup, string $ending): void
    {
        if (!in_array($type, self::TYPES, true) || !is_finite($markup) || $markup < 0 || !in_array($ending, self::ENDINGS, true)) {
            throw new InformationException('Enter a non-negative markup and choose a rounding option.');
        }
        if ($type === 'margin' && $markup >= 100) {
            throw new InformationException('Gross margin must be below 100%.');
        }
    }

    public static function calculate(float $baseCost, string $type, float $markup, string $ending): float
    {
        if ($type === 'margin' && $markup >= 100) {
            throw new InformationException('Gross margin must be below 100%.');
        }

        $sellingPrice = match ($type) {
            'margin' => $baseCost / (1 - $markup / 100),
            'percent' => $baseCost * (1 + $markup / 100),
            'fixed' => $baseCost + $markup,
            default => throw new InformationException('Invalid pricing type.'),
        };

        if (!is_finite($sellingPrice) || $sellingPrice < 0 || $sellingPrice > 99999999) {
            throw new InformationException('The calculated selling price is out of range.');
        }

        $cents = (int) ceil(round($sellingPrice * 100, 7));
        if ($ending !== 'cent') {
            $suffix = (int) $ending;
            $cents += ($suffix - $cents % 100 + 100) % 100;
        }

        return $cents / 100;
    }
}
