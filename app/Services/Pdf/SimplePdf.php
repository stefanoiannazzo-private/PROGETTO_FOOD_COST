<?php

declare(strict_types=1);

namespace App\Services\Pdf;

/**
 * NUOVO (D45) — scrittore PDF minimo, senza dipendenze: pagine A4, font standard (Helvetica, Times) in
 * WinAnsiEncoding (lettere accentate e «€»), linee, rettangoli e un'immagine JPEG.
 * Le coordinate sono in punti dall'angolo in alto a sinistra (y cresce verso il basso).
 */
final class SimplePdf
{
    public const W = 595.28;

    public const H = 841.89;

    private const FONTS = ['Helvetica' => 'F1', 'Helvetica-Bold' => 'F2', 'Times-Roman' => 'F3', 'Times-Bold' => 'F4', 'Times-Italic' => 'F5'];

    /** @var list<string> contenuto di ogni pagina */
    private array $pages = [];

    /** @var array<string, array{data:string,w:int,h:int,gray:bool}> */
    private array $images = [];

    private string $title = '';

    private int $current = 0;

    public function __construct(string $title = '')
    {
        $this->title = $title;
        $this->addPage();
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->current = count($this->pages) - 1;
    }

    /** Torna a scrivere su una pagina già creata (0 = prima), es. per i piè di pagina. */
    public function setPage(int $i): void
    {
        $this->current = max(0, min($i, count($this->pages) - 1));
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    private function out(string $s): void
    {
        $this->pages[$this->current] .= $s."\n";
    }

    /** Testo in WinAnsi (caratteri non rappresentabili → «?»). */
    public static function encode(string $s): string
    {
        $s = str_replace(["\u{00A0}", "\u{202F}"], ' ', $s);
        $enc = @mb_convert_encoding($s, 'CP1252', 'UTF-8');

        return is_string($enc) ? $enc : preg_replace('/[^\x20-\x7E]/', '?', $s);
    }

    public static function width(string $s, string $font, float $size, float $spacing = 0): float
    {
        $w = 0;
        $enc = self::encode($s);
        $table = FontMetrics::WIDTHS[$font];
        $n = strlen($enc);
        for ($i = 0; $i < $n; $i++) {
            $c = ord($enc[$i]);
            $w += $c >= 32 ? $table[$c - 32] : 0;
        }

        return $w * $size / 1000 + $spacing * max(0, $n - 1);
    }

    /** @return list<string> righe che stanno in $max punti (le parole troppo lunghe vanno a capo dove serve) */
    public static function wrap(string $s, string $font, float $size, float $max): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($s)) ?: [] as $para) {
            $cur = '';
            foreach (preg_split('/\s+/u', trim($para)) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }
                $try = $cur === '' ? $word : $cur.' '.$word;
                if (self::width($try, $font, $size) <= $max) {
                    $cur = $try;

                    continue;
                }
                if ($cur !== '') {
                    $lines[] = $cur;
                }
                $cur = $word;
                while (self::width($cur, $font, $size) > $max && mb_strlen($cur) > 1) {
                    $cut = mb_strlen($cur) - 1;
                    while ($cut > 1 && self::width(mb_substr($cur, 0, $cut), $font, $size) > $max) {
                        $cut--;
                    }
                    $lines[] = mb_substr($cur, 0, $cut);
                    $cur = mb_substr($cur, $cut);
                }
            }
            if ($cur !== '') {
                $lines[] = $cur;
            }
        }

        return $lines;
    }

    private static function esc(string $enc): string
    {
        return strtr($enc, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }

    private static function n(float $v): string
    {
        $s = number_format($v, 2, '.', '');

        return rtrim(rtrim($s, '0'), '.') ?: '0';
    }

    /** @param array{0:float,1:float,2:float} $rgb valori 0–1 */
    private static function rgb(array $rgb, bool $stroke = false): string
    {
        return self::n($rgb[0]).' '.self::n($rgb[1]).' '.self::n($rgb[2]).($stroke ? ' RG' : ' rg');
    }

    /** @param 'left'|'center'|'right' $align */
    public function text(float $x, float $y, string $s, string $font = 'Helvetica', float $size = 11, array $rgb = [0.13, 0.13, 0.13], string $align = 'left', float $spacing = 0): void
    {
        $w = self::width($s, $font, $size, $spacing);
        if ($align === 'center') {
            $x -= $w / 2;
        } elseif ($align === 'right') {
            $x -= $w;
        }
        $f = self::FONTS[$font];
        $this->out('BT '.self::rgb($rgb)." /{$f} ".self::n($size).' Tf '.self::n($spacing).' Tc '.self::n($x).' '.self::n(self::H - $y).' Td ('.self::esc(self::encode($s)).') Tj ET');
    }

    public function line(float $x1, float $y1, float $x2, float $y2, array $rgb = [0.8, 0.8, 0.8], float $width = 0.6): void
    {
        $this->out('q '.self::rgb($rgb, true).' '.self::n($width).' w '.self::n($x1).' '.self::n(self::H - $y1).' m '.self::n($x2).' '.self::n(self::H - $y2).' l S Q');
    }

    public function rect(float $x, float $y, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $width = 0.6): void
    {
        $op = $fill && $stroke ? 'B' : ($fill ? 'f' : 'S');
        $this->out('q '.($fill ? self::rgb($fill).' ' : '').($stroke ? self::rgb($stroke, true).' '.self::n($width).' w ' : '')
            .self::n($x).' '.self::n(self::H - $y - $h).' '.self::n($w).' '.self::n($h).' re '.$op.' Q');
    }

    /** JPEG (bytes) disegnato nel riquadro indicato. */
    public function jpeg(string $data, float $x, float $y, float $w, float $h): void
    {
        $info = @getimagesizefromstring($data);
        if (! $info || ($info[2] ?? null) !== IMAGETYPE_JPEG) {
            return;
        }
        $key = 'Im'.(count($this->images) + 1);
        $this->images[$key] = ['data' => $data, 'w' => (int) $info[0], 'h' => (int) $info[1], 'gray' => ($info['channels'] ?? 3) === 1];
        $this->out('q '.self::n($w).' 0 0 '.self::n($h).' '.self::n($x).' '.self::n(self::H - $y - $h)." cm /{$key} Do Q");
    }

    public function output(): string
    {
        $objs = [];  // numero => corpo
        $add = function (string $body) use (&$objs): int {
            $objs[] = $body;

            return count($objs);
        };
        $catalog = $add('');
        $pagesId = $add('');
        $fontIds = [];
        foreach (self::FONTS as $name => $f) {
            $fontIds[$f] = $add("<< /Type /Font /Subtype /Type1 /BaseFont /{$name} /Encoding /WinAnsiEncoding >>");
        }
        $imgIds = [];
        foreach ($this->images as $k => $im) {
            $imgIds[$k] = $add('<< /Type /XObject /Subtype /Image /Width '.$im['w'].' /Height '.$im['h'].' /ColorSpace /'.($im['gray'] ? 'DeviceGray' : 'DeviceRGB')
                .' /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($im['data'])." >>\nstream\n".$im['data']."\nendstream");
        }
        $res = '<< /Font << '.implode(' ', array_map(fn ($f, $id) => "/{$f} {$id} 0 R", array_keys($fontIds), $fontIds)).' >>'
            .($imgIds ? ' /XObject << '.implode(' ', array_map(fn ($k, $id) => "/{$k} {$id} 0 R", array_keys($imgIds), $imgIds)).' >>' : '').' >>';
        $kids = [];
        foreach ($this->pages as $content) {
            $z = function_exists('gzcompress') ? gzcompress($content, 6) : null;
            $stream = $z !== null && $z !== false ? '<< /Length '.strlen($z)." /Filter /FlateDecode >>\nstream\n".$z."\nendstream" : '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
            $cid = $add($stream);
            $kids[] = $add("<< /Type /Page /Parent {$pagesId} 0 R /MediaBox [0 0 ".self::n(self::W).' '.self::n(self::H)."] /Resources {$res} /Contents {$cid} 0 R >>");
        }
        $objs[$catalog - 1] = "<< /Type /Catalog /Pages {$pagesId} 0 R >>";
        $objs[$pagesId - 1] = '<< /Type /Pages /Kids ['.implode(' ', array_map(fn ($k) => "{$k} 0 R", $kids)).'] /Count '.count($kids).' >>';
        $info = $add('<< /Title ('.self::esc(self::encode($this->title)).') /Producer (Ricetta Quadra) /CreationDate (D:'.gmdate('YmdHis').'Z) >>');

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $i => $body) {
            $offsets[$i + 1] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        $pdf .= 'trailer'."\n<< /Size ".(count($objs) + 1)." /Root {$catalog} 0 R /Info {$info} 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        return $pdf;
    }
}
