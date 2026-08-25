<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use NumberFormatter;

/**
 * Money crosses the wire as minor units plus a display string.
 *
 * Integers keep the arithmetic exact; the formatted string means the model never
 * has to guess where the decimal point goes or which symbol to use.
 */
final class Money
{
    public static function format(int $cents, string $currency = 'EUR'): string
    {
        if (class_exists(NumberFormatter::class)) {
            $formatter = new NumberFormatter('en_IE', NumberFormatter::CURRENCY);
            $formatted = $formatter->formatCurrency($cents / 100, $currency);

            if ($formatted !== false) {
                return $formatted;
            }
        }

        return sprintf('%s %s', $currency, number_format($cents / 100, 2, '.', ','));
    }

    /**
     * @return array{cents: int, currency: string, formatted: string}
     */
    public static function describe(int $cents, string $currency = 'EUR'): array
    {
        return [
            'cents' => $cents,
            'currency' => $currency,
            'formatted' => self::format($cents, $currency),
        ];
    }
}
