<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Domain\Costing\Dec;
use App\Services\Menus;
use App\Support\Agenda;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (D45) — PDF del menu degustazione con layout fisso: logo (o nome) del locale in testata,
 * titolo, descrizione, portate con i piatti centrati, prezzo a persona, note e, se viene da una
 * prenotazione, il riquadro con i dati della prenotazione. I costi non compaiono mai.
 */
final class MenuPdf
{
    private const ACCENT = [0.71, 0.27, 0.11];   // terracotta

    private const INK = [0.13, 0.13, 0.13];

    private const SOFT = [0.42, 0.42, 0.42];

    private const RULE = [0.82, 0.78, 0.72];

    private const TOP = 48.0;

    private const BOTTOM = 790.0;

    private SimplePdf $pdf;

    private float $y = self::TOP;

    private string $footer = '';

    /**
     * @param  array|null  $reservation  ['customer' => 'Mario Rossi', 'date' => 'Y-m-d', 'time' => '20:30', 'people' => 12]
     */
    public static function render(string $cid, object $menu, ?array $reservation = null): string
    {
        $self = new self;

        return $self->build($cid, $menu, $reservation);
    }

    public static function filename(object $menu): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $menu->name))), '-');

        return 'menu-'.($slug !== '' ? $slug : 'degustazione').'.pdf';
    }

    private function build(string $cid, object $menu, ?array $reservation): string
    {
        $this->pdf = new SimplePdf($menu->name);
        $co = DB::table('companies')->where('id', $cid)->first(['name', 'phone', 'address', 'city', 'postal_code', 'province']);
        $addr = trim(implode(' ', array_filter([$co->address ?? null, trim(($co->postal_code ?? '').' '.($co->city ?? '')), ($co->province ?? null) ? '('.$co->province.')' : null])));
        $this->footer = implode(' · ', array_filter([$co->name ?? null, $addr ?: null, ($co->phone ?? null) ? 'tel. '.$co->phone : null]));
        $cx = SimplePdf::W / 2;

        // ---------- testata: logo o nome del locale ----------
        $logo = Menus::logo($cid);
        if ($logo) {
            $maxW = 190.0;
            $maxH = 78.0;
            $s = min($maxW / max(1, $logo['w']), $maxH / max(1, $logo['h']));
            $w = $logo['w'] * $s;
            $h = $logo['h'] * $s;
            $this->pdf->jpeg($logo['data'], $cx - $w / 2, $this->y, $w, $h);
            $this->y += $h + 10;
        } else {
            $this->y += 18;
            $this->pdf->text($cx, $this->y, (string) ($co->name ?? ''), 'Times-Bold', 22, self::INK, 'center');
            $this->y += 10;
        }
        if ($addr || ($co->phone ?? null)) {
            $this->y += 10;
            $this->pdf->text($cx, $this->y, implode(' · ', array_filter([$addr ?: null, ($co->phone ?? null) ? 'tel. '.$co->phone : null])), 'Helvetica', 8.5, self::SOFT, 'center');
        }
        $this->y += 16;
        $this->pdf->line(150, $this->y, SimplePdf::W - 150, $this->y, self::RULE, 0.8);
        $this->y += 28;

        // ---------- titolo e descrizione ----------
        foreach (SimplePdf::wrap($menu->name, 'Times-Bold', 26, 440) as $l) {
            $this->pdf->text($cx, $this->y, $l, 'Times-Bold', 26, self::INK, 'center');
            $this->y += 30;
        }
        $sub = array_filter([
            self::validity($menu->valid_from, $menu->valid_to),
            $menu->min_guests ? 'minimo '.$menu->min_guests.' persone' : null,
        ]);
        if ($sub) {
            $this->pdf->text($cx, $this->y - 6, mb_strtoupper(implode('  ·  ', $sub)), 'Helvetica', 8, self::ACCENT, 'center', 1.2);
            $this->y += 12;
        }
        if ($menu->description) {
            $this->y += 4;
            foreach (SimplePdf::wrap($menu->description, 'Times-Italic', 12.5, 400) as $l) {
                $this->pdf->text($cx, $this->y, $l, 'Times-Italic', 12.5, self::SOFT, 'center');
                $this->y += 16;
            }
        }
        $this->y += 14;

        // ---------- prenotazione ----------
        if ($reservation) {
            $rows = array_values(array_filter([
                ($reservation['customer'] ?? '') !== '' ? ['Prenotazione di', $reservation['customer']] : null,
                ['Quando', Agenda::dateLabel($reservation['date']).' alle '.$reservation['time']],
                ['Persone', (string) $reservation['people']],
                $menu->price_per_person !== null ? ['Totale indicativo', self::euro(Dec::of($menu->price_per_person)->times((int) $reservation['people'])->toFixed(2)).' ('.$reservation['people'].' × '.self::euro($menu->price_per_person).')'] : null,
            ]));
            $h = 16 + count($rows) * 16;
            $this->y += 2;
            $x = 110.0;
            $this->pdf->rect($x, $this->y, SimplePdf::W - 2 * $x, $h, [0.98, 0.96, 0.93], self::RULE, 0.6);
            $yy = $this->y + 18;
            foreach ($rows as [$k, $v]) {
                $this->pdf->text($x + 18, $yy, $k, 'Helvetica', 9, self::SOFT);
                $this->pdf->text($x + 130, $yy, $v, 'Helvetica-Bold', 10, self::INK);
                $yy += 16;
            }
            $this->y += $h + 22;
        }

        // ---------- portate ----------
        $courses = [];
        foreach (Menus::items($cid, $menu->id) as $it) {
            if ($it['kind'] === 'extra' || ! $it['showInPdf']) {
                continue;
            }
            $courses[$it['course']][] = $it;
        }
        foreach ($courses as $course => $list) {
            $this->need(60);
            $this->courseTitle((string) $course);
            foreach ($list as $it) {
                $name = Menus::displayName($it);
                $nameLines = SimplePdf::wrap($name, 'Times-Roman', 15, 420);
                $noteLines = $it['note'] ? SimplePdf::wrap($it['note'], 'Times-Italic', 11, 380) : [];
                $this->need(count($nameLines) * 19 + count($noteLines) * 14 + 8);
                foreach ($nameLines as $l) {
                    $this->pdf->text($cx, $this->y, $l, 'Times-Roman', 15, self::INK, 'center');
                    $this->y += 19;
                }
                foreach ($noteLines as $l) {
                    $this->pdf->text($cx, $this->y - 3, $l, 'Times-Italic', 11, self::SOFT, 'center');
                    $this->y += 14;
                }
                $this->y += 5;
            }
            $this->y += 8;
        }

        // ---------- prezzo e note ----------
        if ($menu->price_per_person !== null) {
            $this->need(70);
            $this->y += 6;
            $this->pdf->line($cx - 60, $this->y, $cx + 60, $this->y, self::RULE, 0.8);
            $this->y += 30;
            $this->pdf->text($cx, $this->y, self::euro($menu->price_per_person).' a persona', 'Times-Bold', 20, self::INK, 'center');
            $this->y += 16;
            $this->pdf->text($cx, $this->y, 'IVA inclusa', 'Helvetica', 8.5, self::SOFT, 'center');
            $this->y += 18;
        }
        if ($menu->pdf_notes) {
            $lines = SimplePdf::wrap($menu->pdf_notes, 'Times-Italic', 11.5, 420);
            $this->need(count($lines) * 15 + 10);
            $this->y += 6;
            foreach ($lines as $l) {
                $this->pdf->text($cx, $this->y, $l, 'Times-Italic', 11.5, self::INK, 'center');
                $this->y += 15;
            }
        }

        $this->footers();

        return $this->pdf->output();
    }

    private function courseTitle(string $course): void
    {
        $cx = SimplePdf::W / 2;
        $t = mb_strtoupper($course);
        $w = SimplePdf::width($t, 'Helvetica-Bold', 9.5, 2);
        $this->pdf->text($cx, $this->y, $t, 'Helvetica-Bold', 9.5, self::ACCENT, 'center', 2);
        $this->pdf->line($cx - $w / 2 - 46, $this->y - 3.5, $cx - $w / 2 - 12, $this->y - 3.5, self::ACCENT, 0.6);
        $this->pdf->line($cx + $w / 2 + 12, $this->y - 3.5, $cx + $w / 2 + 46, $this->y - 3.5, self::ACCENT, 0.6);
        $this->y += 24;
    }

    /** Nuova pagina se lo spazio restante non basta. */
    private function need(float $h): void
    {
        if ($this->y + $h > self::BOTTOM) {
            $this->pdf->addPage();
            $this->y = self::TOP + 20;
        }
    }

    private function footers(): void
    {
        $n = $this->pdf->pageCount();
        for ($i = 0; $i < $n; $i++) {
            $this->pdf->setPage($i);
            $this->pdf->line(60, 806, SimplePdf::W - 60, 806, self::RULE, 0.5);
            $this->pdf->text(SimplePdf::W / 2, 820, 'Per allergie e intolleranze rivolgiti al personale prima di ordinare.', 'Helvetica', 7.5, self::SOFT, 'center');
            if ($this->footer !== '') {
                $this->pdf->text(SimplePdf::W / 2, 831, $this->footer.($n > 1 ? '  ·  pagina '.($i + 1).' di '.$n : ''), 'Helvetica', 7.5, self::SOFT, 'center');
            }
        }
    }

    public static function euro(string|int|float $v): string
    {
        return number_format((float) $v, 2, ',', '.').' €';
    }

    public static function validity(?string $from, ?string $to): ?string
    {
        $f = fn (string $d) => (int) date('j', strtotime($d)).' '.['', 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'][(int) date('n', strtotime($d))];
        if ($from && $to) {
            return $from === $to ? $f($from).' '.date('Y', strtotime($from)) : 'dal '.$f($from).' al '.$f($to).' '.date('Y', strtotime($to));
        }
        if ($from) {
            return 'dal '.$f($from).' '.date('Y', strtotime($from));
        }

        return $to ? 'fino al '.$f($to).' '.date('Y', strtotime($to)) : null;
    }
}
