<?php

namespace App\Support;

/**
 * NUOVO — formato della confezione ricavato dal nome del prodotto, solo quando l'unità è scritta
 * (es. «tanica3L» → 3 l, «vasc.1,5k» → 1,5 kg, «400g», «GLASSA 500ml», «2x5lt» → 10 l).
 * Sigle senza unità come «B.0,25» non vengono interpretate: serve la conferma di una persona.
 */
class PackSize
{
    private const UNITS = ['kg' => 'kg', 'k' => 'kg', 'g' => 'g', 'gr' => 'g', 'grammi' => 'g', 'l' => 'l', 'lt' => 'l', 'litri' => 'l', 'ml' => 'ml', 'cl' => 'cl'];

    /** @return array{qty: string, unit: string}|null */
    public static function fromName(?string $name): ?array
    {
        $s = mb_strtolower((string) $name);
        $num = '(\d+(?:[.,]\d+)?)';
        $unit = '(kg|k|grammi|gr|g|litri|lt|l|ml|cl)(?![a-z])';
        if (preg_match("/{$num}\s*x\s*{$num}\s*{$unit}/u", $s, $m)) {
            $qty = (float) str_replace(',', '.', $m[1]) * (float) str_replace(',', '.', $m[2]);

            return ['qty' => self::fmt($qty), 'unit' => self::UNITS[$m[3]]];
        }
        if (preg_match_all("/(?<![a-z0-9]){$num}\s*{$unit}|(?<=[a-z.]){$num}\s*{$unit}/u", $s, $all, PREG_SET_ORDER)) {
            $m = end($all);
            $q = $m[1] !== '' ? $m[1] : $m[3];
            $u = $m[2] !== '' ? $m[2] : $m[4];
            $qty = (float) str_replace(',', '.', $q);
            if ($qty > 0) {
                return ['qty' => self::fmt($qty), 'unit' => self::UNITS[$u]];
            }
        }

        return null;
    }

    /**
     * NUOVO (R31) — confezioni a pezzi scritte con le sigle dei distributori:
     * «G80 P56» (56 pezzi da 80 g), «GR.90PZ.20», «Gr90 P48», «PZ24», «PZ.24», «144 PZ», «20 pezzi da 90 g».
     * Restituisce il numero di pezzi (≥ 2) e, se scritto, il peso/volume del pezzo.
     *
     * @return array{count: int, piece: ?array{qty: string, unit: string}}|null
     */
    public static function pieces(?string $name): ?array
    {
        $s = mb_strtolower((string) $name);
        $num = '(\d+(?:[.,]\d+)?)';
        // peso del pezzo: «90 g», «90gr», oppure con la sigla prima: «g80», «gr90», «gr.90», «g.80»
        $piece = null;
        if (preg_match("/(?<![a-z])(kg|gr|g|ml|cl|lt)\.?\s*{$num}(?![\d.,]*\s*(?:kg|gr|g|ml|cl|lt|l)(?![a-z]))/u", $s, $m) && (float) str_replace(',', '.', $m[2]) > 0) {
            $piece = ['qty' => self::fmt((float) str_replace(',', '.', $m[2])), 'unit' => self::UNITS[$m[1]]];
        } elseif (preg_match("/{$num}\s*(kg|grammi|gr|g|ml|cl|lt)(?![a-z])/u", $s, $m) && (float) str_replace(',', '.', $m[1]) > 0) {
            $piece = ['qty' => self::fmt((float) str_replace(',', '.', $m[1])), 'unit' => self::UNITS[$m[2]]];
        }
        // numero di pezzi: «pz24», «pz.20», «pzz 12», «pezzi 20», «p56» (solo accanto a un peso), «144 pz», «20 pezzi»
        $count = null;
        if (preg_match('/(?<![a-z])(?:pz|pzz|pezzi|pcs)\.?\s*(\d{1,4})(?![\d.,])/u', $s, $m)) {
            $count = (int) $m[1];
        } elseif (preg_match('/(?<![\d.,])(\d{1,4})\s*(?:pz|pzz|pezzi|pcs)(?![a-z])/u', $s, $m)) {
            $count = (int) $m[1];
        } elseif ($piece && preg_match('/(?<![a-z])p\.?\s*(\d{1,4})(?![\d.,])/u', $s, $m)) {
            $count = (int) $m[1];
        } elseif ($piece && preg_match('/p\.?(\d{1,4})(?=\s*(?:kg|gr|g)\.?\s*\d)/u', $s, $m)) {
            $count = (int) $m[1]; // attaccato al nome: «biancop20G90»
        }
        if ($count === null || $count < 2) {
            return null;
        }

        return ['count' => $count, 'piece' => $piece];
    }

    private static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }
}
