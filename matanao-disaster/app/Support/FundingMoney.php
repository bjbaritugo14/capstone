<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

class FundingMoney
{
    public const INPUT_PATTERN = '/^\d{1,12}(?:\.\d{1,2})?$/D';

    public static function centavos(string|int $amount, string $field = 'amount'): int
    {
        if (! preg_match(self::INPUT_PATTERN, (string) $amount)) {
            throw ValidationException::withMessages([$field => 'Enter a nonnegative amount with up to two decimal places.']);
        }

        [$whole, $fraction] = array_pad(explode('.', (string) $amount, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public static function decimal(int $centavos, string $separator = ''): string
    {
        $whole = (string) intdiv($centavos, 100);
        if ($separator !== '') {
            $whole = preg_replace('/\B(?=(?:\d{3})+(?!\d))/', $separator, $whole);
        }

        return $whole.'.'.str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function pesos(?int $centavos): string
    {
        return $centavos === null ? '—' : '₱'.self::decimal($centavos, ',');
    }
}
