<?php

declare(strict_types=1);

namespace App\Mcp;

/** NUOVO (D41) — numeri leggibili per l'assistente: niente decimali infiniti, euro all'italiana nei testi. */
final class Fmt
{
    public static function n(mixed $v, int $dec = 2): ?float
    {
        if ($v === null || $v === '' || ! is_numeric($v)) {
            return null;
        }

        return round((float) $v, $dec);
    }

    public static function eur(mixed $v, int $dec = 2): string
    {
        $n = self::n($v, $dec);

        return $n === null ? '—' : number_format($n, $dec, ',', '.').' €';
    }

    public static function num(mixed $v, int $dec = 2): string
    {
        $n = self::n($v, $dec);
        if ($n === null) {
            return '—';
        }
        $s = number_format($n, $dec, ',', '.');

        return str_contains($s, ',') ? rtrim(rtrim($s, '0'), ',') : $s;
    }

    public static function pct(mixed $v, int $dec = 1): string
    {
        $n = self::n($v, $dec);

        return $n === null ? '—' : number_format($n, $dec, ',', '.').'%';
    }

    /** «al kg», «al litro», «al pezzo», «per 24 pz» */
    public static function per(?string $content, ?string $unit): string
    {
        if (! $unit) {
            return '';
        }
        $c = (float) ($content ?? '1');
        if (abs($c - 1) < 1e-9) {
            return match ($unit) {
                'pz' => 'al pezzo',
                'l' => 'al litro',
                default => "al {$unit}",
            };
        }

        return 'per '.self::num($c, 3)." {$unit}";
    }

    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
