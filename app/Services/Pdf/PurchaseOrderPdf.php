<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Services\Menus;
use App\Services\Purchasing;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (D57) — PDF dell'ordine a un fornitore: logo o nome del locale, numero e data, fornitore e agente,
 * consegna richiesta, righe (quantità, unità d'ordine, prodotto, codice articolo) e note.
 * I prezzi non compaiono: il prezzo lo fa la fattura.
 */
final class PurchaseOrderPdf
{
    private const ACCENT = [0.06, 0.36, 0.23];   // verde Ricetta Quadra

    private const INK = [0.13, 0.13, 0.13];

    private const SOFT = [0.42, 0.42, 0.42];

    private const RULE = [0.85, 0.82, 0.77];

    private const LEFT = 48.0;

    private const RIGHT = 547.0;

    private const BOTTOM = 790.0;

    private SimplePdf $pdf;

    private float $y = 48.0;

    private string $footer = '';

    public static function render(string $cid, object $order): string
    {
        return (new self)->build($cid, $order);
    }

    public static function filename(object $order): string
    {
        $who = $order->supplier_name ?: Purchasing::NO_SUPPLIER;
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $who))), '-');

        return 'ordine-'.$order->number.'-'.($slug !== '' ? $slug : 'fornitore').'.pdf';
    }

    private function build(string $cid, object $order): string
    {
        $this->pdf = new SimplePdf('Ordine n. '.$order->number);
        $co = DB::table('companies')->where('id', $cid)->first(['name', 'phone', 'address', 'city', 'postal_code', 'province']);
        $addr = trim(implode(' ', array_filter([$co->address ?? null, trim(($co->postal_code ?? '').' '.($co->city ?? '')), ($co->province ?? null) ? '('.$co->province.')' : null])));
        $by = $order->created_by ? DB::table('users')->where('id', $order->created_by)->first(['name', 'email']) : null;
        $this->footer = implode(' · ', array_filter([$co->name ?? null, $addr ?: null, ($co->phone ?? null) ? 'tel. '.$co->phone : null]));

        // ---------- testata: logo o nome del locale a sinistra, ordine a destra ----------
        $logo = Menus::logo($cid);
        $top = $this->y;
        if ($logo) {
            $s = min(160.0 / max(1, $logo['w']), 60.0 / max(1, $logo['h']));
            $this->pdf->jpeg($logo['data'], self::LEFT, $top, $logo['w'] * $s, $logo['h'] * $s);
            $this->y = $top + $logo['h'] * $s + 14;
        } else {
            $this->pdf->text(self::LEFT, $top + 20, (string) ($co->name ?? ''), 'Helvetica-Bold', 18, self::INK);
            $this->y = $top + 34;
        }
        if ($addr) {
            $this->pdf->text(self::LEFT, $this->y, $addr, 'Helvetica', 9, self::SOFT);
            $this->y += 12;
        }
        if ($co->phone ?? null) {
            $this->pdf->text(self::LEFT, $this->y, 'tel. '.$co->phone, 'Helvetica', 9, self::SOFT);
            $this->y += 12;
        }
        $this->pdf->text(self::RIGHT, $top + 18, 'ORDINE N. '.$order->number, 'Helvetica-Bold', 15, self::ACCENT, 'right', 0.5);
        $this->pdf->text(self::RIGHT, $top + 34, 'del '.self::date(substr((string) $order->created_at, 0, 10)), 'Helvetica', 10, self::INK, 'right');
        if ($order->delivery_date) {
            $this->pdf->text(self::RIGHT, $top + 49, 'Consegna richiesta: '.self::date((string) $order->delivery_date), 'Helvetica-Bold', 10, self::INK, 'right');
        }
        $this->y = max($this->y, $top + 62) + 14;

        // ---------- destinatario ----------
        $sup = $order->supplier_name ? DB::table('suppliers')->where('company_id', $cid)->where('name', $order->supplier_name)->first() : null;
        $this->pdf->rect(self::LEFT, $this->y, self::RIGHT - self::LEFT, 46, [0.97, 0.96, 0.94], self::RULE);
        $this->pdf->text(self::LEFT + 12, $this->y + 17, 'Spett.le', 'Helvetica', 8.5, self::SOFT);
        $this->pdf->text(self::LEFT + 12, $this->y + 33, $order->supplier_name ?: Purchasing::NO_SUPPLIER, 'Helvetica-Bold', 12.5, self::INK);
        $contact = implode(' · ', array_filter([($sup->agent_name ?? null) ? 'alla c.a. di '.$sup->agent_name : null, $sup->email ?? null, ($sup->phone ?? null) ? 'tel. '.$sup->phone : null]));
        if ($contact !== '') {
            $this->pdf->text(self::RIGHT - 12, $this->y + 33, $contact, 'Helvetica', 9, self::SOFT, 'right');
        }
        $this->y += 66;

        // ---------- righe ----------
        $lines = json_decode((string) $order->lines, true) ?: [];
        $cols = ['qty' => self::LEFT + 8, 'unit' => self::LEFT + 62, 'name' => self::LEFT + 178, 'code' => self::RIGHT - 8];
        $head = function () use ($cols) {
            $this->pdf->rect(self::LEFT, $this->y, self::RIGHT - self::LEFT, 20, self::ACCENT);
            foreach ([['qty', 'Q.tà', 'left'], ['unit', 'Unità', 'left'], ['name', 'Prodotto', 'left'], ['code', 'Codice', 'right']] as [$k, $t, $al]) {
                $this->pdf->text($cols[$k], $this->y + 13.5, $t, 'Helvetica-Bold', 9, [1, 1, 1], $al);
            }
            $this->y += 20;
        };
        $head();
        foreach ($lines as $i => $l) {
            $name = SimplePdf::wrap((string) $l['name'], 'Helvetica', 10, $cols['code'] - $cols['name'] - 70);
            $h = 8 + 13 * count($name);
            if ($this->y + $h > self::BOTTOM) {
                $this->pdf->addPage();
                $this->y = 48;
                $head();
            }
            if ($i % 2 === 1) {
                $this->pdf->rect(self::LEFT, $this->y, self::RIGHT - self::LEFT, $h, [0.98, 0.97, 0.96]);
            }
            $this->pdf->text($cols['qty'], $this->y + 15, Purchasing::num((string) $l['qty']), 'Helvetica-Bold', 10.5, self::INK);
            $this->pdf->text($cols['unit'], $this->y + 15, (string) $l['packLabel'], 'Helvetica', 9.5, self::INK);
            foreach ($name as $j => $row) {
                $this->pdf->text($cols['name'], $this->y + 15 + 13 * $j, $row, 'Helvetica', 10, self::INK);
            }
            if (! empty($l['supplierCode'])) {
                $this->pdf->text($cols['code'], $this->y + 15, (string) $l['supplierCode'], 'Helvetica', 9, self::SOFT, 'right');
            }
            $this->y += $h;
            $this->pdf->line(self::LEFT, $this->y, self::RIGHT, $this->y, self::RULE, 0.5);
        }
        $this->y += 14;
        $this->need(30);
        $this->pdf->text(self::LEFT, $this->y, count($lines).(count($lines) === 1 ? ' riga' : ' righe'), 'Helvetica', 9, self::SOFT);
        $this->y += 18;

        // ---------- note e firma ----------
        if ($order->notes) {
            $rows = SimplePdf::wrap((string) $order->notes, 'Helvetica', 10, self::RIGHT - self::LEFT);
            $this->need(18 + 13 * count($rows));
            $this->pdf->text(self::LEFT, $this->y, 'Note', 'Helvetica-Bold', 10, self::INK);
            $this->y += 14;
            foreach ($rows as $r) {
                $this->pdf->text(self::LEFT, $this->y, $r, 'Helvetica', 10, self::INK);
                $this->y += 13;
            }
            $this->y += 8;
        }
        if ($by) {
            $this->need(30);
            $this->pdf->text(self::LEFT, $this->y + 6, 'Ordine inviato da '.$by->name.' · per conferme e risposte: '.$by->email, 'Helvetica', 9, self::SOFT);
        }
        $this->footers();

        return $this->pdf->output();
    }

    private function need(float $h): void
    {
        if ($this->y + $h > self::BOTTOM) {
            $this->pdf->addPage();
            $this->y = 48;
        }
    }

    private function footers(): void
    {
        $n = $this->pdf->pageCount();
        for ($i = 0; $i < $n; $i++) {
            $this->pdf->setPage($i);
            $this->pdf->line(self::LEFT, 818, self::RIGHT, 818, self::RULE, 0.5);
            $text = $this->footer.($n > 1 ? '  ·  pagina '.($i + 1).' di '.$n : '');
            if (trim($text) !== '') {
                $this->pdf->text(SimplePdf::W / 2, 831, $text, 'Helvetica', 7.5, self::SOFT, 'center');
            }
        }
    }

    public static function date(string $ymd): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : $ymd;
    }
}
