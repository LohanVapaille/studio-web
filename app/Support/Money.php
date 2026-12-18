<?php

namespace App\Support;

/** Formatage des montants à la française : « 1 234,56 € ». */
final class Money
{
    public static function eur(float|int|string|null $amount, bool $signed = false, int $decimals = 2): string
    {
        $value = round((float) $amount, 2);
        $formatted = number_format(abs($value), $decimals, ',', "\u{202F}") . "\u{00A0}€";

        return match (true) {
            $value < 0 => '−' . $formatted,
            $signed && $value > 0 => '+' . $formatted,
            default => $formatted,
        };
    }

    /** Montant saisi en français (« 12,50 », « 1 200 ») vers float, ou null s'il est illisible. */
    public static function parse(mixed $input): ?float
    {
        if (is_int($input) || is_float($input)) {
            return (float) $input;
        }

        $clean = str_replace([' ', "\u{00A0}", "\u{202F}", '€'], '', trim((string) $input));
        $clean = str_replace(',', '.', $clean);

        return is_numeric($clean) ? (float) $clean : null;
    }

    public static function percent(float $ratio): string
    {
        return number_format($ratio * 100, 0, ',', "\u{202F}") . "\u{00A0}%";
    }
}
