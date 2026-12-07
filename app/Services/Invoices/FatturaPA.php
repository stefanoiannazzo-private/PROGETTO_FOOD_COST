<?php

declare(strict_types=1);

namespace App\Services\Invoices;

use App\Domain\Costing\Dec;
use App\Support\AppError;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * NUOVO — Lettura delle fatture elettroniche dei fornitori (tracciato FatturaPA/SDI).
 *
 * Accetta .xml, .xml.p7m (firmato CAdES, anche in base64) e .zip (anche annidati, come quelli
 * scaricati dal cassetto fiscale). Un file può contenere più fatture (più FatturaElettronicaBody).
 * Nessuna chiamata esterna: tutto avviene sul server.
 */
final class FatturaPA
{
    private const MAX_FILES = 200;

    private const MAX_XML_BYTES = 8 * 1024 * 1024;

    /**
     * Estrae i documenti XML da un file caricato.
     *
     * @return list<array{name: string, xml?: string, error?: string}>
     */
    public static function extract(string $bytes, string $name, int $depth = 0): array
    {
        $lower = mb_strtolower($name);
        if (str_starts_with($bytes, "PK\x03\x04") || str_ends_with($lower, '.zip')) {
            return self::fromZip($bytes, $name, $depth);
        }
        // file di metadati dello SDI e ricevute: non sono fatture. Dentro uno .zip si saltano in silenzio,
        // caricati da soli si spiega quale file serve (prima venivano scartati senza alcun messaggio).
        $sdi = self::sdiMessage($bytes);
        if ($sdi !== null || preg_match('/_(MT|RC|NS|MC|NE|DT|AT|EC|SE)_\d+\.xml$/i', $name)) {
            if ($depth > 0) {
                return [];
            }
            $file = $sdi['file'] ?? null;

            return [['name' => $name, 'error' => ($sdi['label'] ?? 'Questo è un file di servizio dello SDI')
                .', non la fattura. Carica il file della fattura'.($file ? " «{$file}»" : ' (di solito termina con .xml.p7m o .xml)').'.']];
        }
        $xml = self::toXml($bytes);
        if ($xml !== null) {
            $xml = self::toUtf8($xml);
        }
        if ($xml === null) {
            return [['name' => $name, 'error' => 'Non è una fattura elettronica leggibile (serve il file .xml o .xml.p7m).']];
        }

        return [['name' => $name, 'xml' => $xml]];
    }

    /** @return list<array{name: string, xml?: string, error?: string}> */
    private static function fromZip(string $bytes, string $name, int $depth): array
    {
        if ($depth > 2) {
            return [];
        }
        if (! class_exists(ZipArchive::class)) {
            return [['name' => $name, 'error' => 'Il server non può aprire i file .zip: carica i singoli .xml.']];
        }
        $tmp = tempnam(sys_get_temp_dir(), 'fpa');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive;
        $out = [];
        try {
            if ($zip->open($tmp) !== true) {
                return [['name' => $name, 'error' => 'Archivio .zip non valido.']];
            }
            for ($i = 0; $i < $zip->numFiles && count($out) < self::MAX_FILES; $i++) {
                $st = $zip->statIndex($i);
                $entry = (string) ($st['name'] ?? '');
                if ($entry === '' || str_ends_with($entry, '/') || str_contains($entry, '__MACOSX') || ($st['size'] ?? 0) > self::MAX_XML_BYTES) {
                    continue;
                }
                $base = basename($entry);
                $l = mb_strtolower($base);
                if (! (str_ends_with($l, '.xml') || str_ends_with($l, '.p7m') || str_ends_with($l, '.zip'))) {
                    continue;
                }
                $content = $zip->getFromIndex($i);
                if ($content === false) {
                    continue;
                }
                array_push($out, ...self::extract($content, $base, $depth + 1));
            }
            $zip->close();
        } finally {
            @unlink($tmp);
        }

        return $out === [] ? [['name' => $name, 'error' => 'Nell’archivio non ci sono fatture .xml o .p7m.']] : $out;
    }

    /**
     * Riconosce i messaggi dello SDI (metadati, ricevute, notifiche) dal contenuto.
     *
     * @return array{label: string, file: ?string}|null
     */
    private static function sdiMessage(string $bytes): ?array
    {
        $head = substr(self::stripBom($bytes), 0, 4000);
        if (! str_starts_with(ltrim($head), '<') || ! preg_match('/<(?:[A-Za-z0-9_]+:)?(FileMetadati|RicevutaConsegna|NotificaScarto|NotificaMancataConsegna|NotificaEsito|NotificaDecorrenzaTermini|AttestazioneTrasmissioneFattura|NotificaEsitoCommittente|ScartoEsitoCommittente)\b/', $head, $m)) {
            return null;
        }
        $label = $m[1] === 'FileMetadati' ? 'Questo è il file dei metadati dello SDI' : 'Questa è una ricevuta o notifica dello SDI';
        $file = preg_match('/<NomeFile>\s*([^<\s]+)\s*<\/NomeFile>/', $head, $f) ? $f[1] : null;

        return ['label' => $label, 'file' => $file];
    }

    /** XML in chiaro da .xml, .p7m binario o .p7m in base64. */
    public static function toXml(string $bytes): ?string
    {
        $bytes = self::stripBom($bytes);
        if (self::looksLikeInvoice($bytes) && ! self::isDer($bytes)) {
            return $bytes;
        }
        // .p7m salvato in base64
        $trim = trim($bytes);
        if (! self::isDer($bytes) && preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', $trim)) {
            $dec = base64_decode(preg_replace('/\s+/', '', $trim), true);
            if ($dec !== false) {
                $bytes = $dec;
            }
        }
        if (self::isDer($bytes)) {
            $xml = self::unwrapP7m($bytes);

            return $xml !== null && self::looksLikeInvoice($xml) ? $xml : null;
        }

        return null;
    }

    /**
     * NUOVO (R27) — l'XML si conserva nel database (UTF-8): una fattura dichiarata windows-1252 o ISO-8859-1
     * (es. Passepartout) con lettere accentate faceva fallire il salvataggio («Errore interno»).
     * Si converte nella codifica dichiarata e si riscrive la dichiarazione.
     */
    public static function toUtf8(string $xml): string
    {
        $declared = preg_match('/^<\?xml[^>]*encoding=(["\'])([^"\']+)\1/i', $xml, $m) ? strtoupper($m[2]) : 'UTF-8';
        if (in_array($declared, ['UTF-8', 'UTF8'], true) && mb_check_encoding($xml, 'UTF-8')) {
            return $xml;
        }
        if (! in_array($declared, ['UTF-8', 'UTF8'], true) && mb_check_encoding($xml, 'UTF-8') && ! preg_match('/[\x80-\xFF]/', $xml)) {
            // solo ASCII: basta cambiare la dichiarazione
        } else {
            $from = match ($declared) {
                'ISO-8859-1', 'LATIN1', 'ISO8859-1' => 'ISO-8859-1',
                'ISO-8859-15', 'LATIN9' => 'ISO-8859-15',
                default => 'Windows-1252', // anche un «UTF-8» che non lo è davvero
            };
            $xml = (string) mb_convert_encoding($xml, 'UTF-8', $from);
        }

        return (string) preg_replace('/^(<\?xml[^>]*encoding=)(["\'])[^"\']*\2/i', '$1"UTF-8"', $xml);
    }

    private static function isDer(string $b): bool
    {
        return $b !== '' && $b[0] === "\x30";
    }

    private static function stripBom(string $b): string
    {
        return str_starts_with($b, "\xEF\xBB\xBF") ? substr($b, 3) : $b;
    }

    private static function looksLikeInvoice(string $b): bool
    {
        return stripos($b, 'FatturaElettronica') !== false && stripos($b, 'FatturaElettronicaBody') !== false;
    }

    /** Contenuto di una busta CAdES (.p7m): prima con OpenSSL, poi leggendo la struttura DER a mano. */
    private static function unwrapP7m(string $der): ?string
    {
        if (function_exists('openssl_cms_verify')) {
            $in = tempnam(sys_get_temp_dir(), 'p7m');
            $out = tempnam(sys_get_temp_dir(), 'xml');
            file_put_contents($in, $der);
            try {
                // NOVERIFY: interessa il contenuto, non la validità della firma
                $ok = @openssl_cms_verify($in, OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY, null, [], null, $out, null, null, OPENSSL_ENCODING_DER);
                $xml = $ok ? (string) file_get_contents($out) : '';
                if ($xml !== '') {
                    return self::stripBom($xml);
                }
            } finally {
                @unlink($in);
                @unlink($out);
            }
        }

        $xml = self::derContent($der);
        if ($xml !== null && self::looksLikeInvoice($xml)) {
            return $xml;
        }

        return self::salvage($der);
    }

    /**
     * Lettura minima DER/BER: concatena gli OCTET STRING (anche spezzati, anche a lunghezza indefinita)
     * che contengono l'XML. Non lancia mai eccezioni: su un file malformato restituisce null.
     */
    private static function derContent(string $der): ?string
    {
        $size = strlen($der);
        $chunks = [];
        // legge gli elementi da $pos fino a $end (o fino al marcatore 00 00 se $indef); restituisce la posizione raggiunta
        $walk = function (int $pos, int $end, bool $indef, int $depth) use (&$walk, $der, $size, &$chunks): int {
            if ($depth > 40) {
                throw new \RuntimeException('troppo annidato');
            }
            while ($pos < $end) {
                if ($pos + 1 >= $size) {
                    throw new \RuntimeException('fine inattesa');
                }
                $tag = ord($der[$pos]);
                if ($tag === 0 && ord($der[$pos + 1]) === 0) {
                    if ($indef) {
                        return $pos + 2; // fine del contenuto a lunghezza indefinita
                    }
                    throw new \RuntimeException('marcatore di fine inatteso');
                }
                if (($tag & 0x1F) === 0x1F) {
                    throw new \RuntimeException('tag esteso non gestito');
                }
                $lenByte = ord($der[$pos + 1]);
                $pos += 2;
                $constructed = ($tag & 0x20) !== 0;
                if ($lenByte === 0x80) {
                    if (! $constructed) {
                        throw new \RuntimeException('lunghezza indefinita su elemento semplice');
                    }
                    $pos = $walk($pos, $end, true, $depth + 1);

                    continue;
                }
                if ($lenByte & 0x80) {
                    $n = $lenByte & 0x7F;
                    if ($n > 4 || $pos + $n > $size) {
                        throw new \RuntimeException('lunghezza non valida');
                    }
                    $len = 0;
                    for ($i = 0; $i < $n; $i++) {
                        $len = ($len << 8) | ord($der[$pos + $i]);
                    }
                    $pos += $n;
                } else {
                    $len = $lenByte;
                }
                if ($pos + $len > $end) {
                    throw new \RuntimeException('lunghezza oltre la fine');
                }
                if ($constructed) {
                    $walk($pos, $pos + $len, false, $depth + 1);
                } elseif ($tag === 0x04) {
                    $chunks[] = substr($der, $pos, $len);
                }
                $pos += $len;
            }
            if ($indef) {
                throw new \RuntimeException('manca il marcatore di fine');
            }

            return $pos;
        };
        try {
            $walk(0, $size, false, 0);
        } catch (\RuntimeException) {
            return null;
        }

        return self::cutXml(implode('', $chunks));
    }

    /** Dal primo «<» alla chiusura di FatturaElettronica. */
    private static function cutXml(string $all): ?string
    {
        $start = strpos($all, '<');
        if ($start === false) {
            return null;
        }
        $all = substr($all, $start);
        if (preg_match('/<\/(?:[A-Za-z0-9_]+:)?FatturaElettronica>/', $all, $m, PREG_OFFSET_CAPTURE)) {
            $all = substr($all, 0, $m[0][1] + strlen($m[0][0]));
        }

        return $all;
    }

    /**
     * NUOVO (R27) — .p7m danneggiato: succede quando il file firmato passa per un programma che lo tratta come testo
     * (alcune webmail/PEC, copia-incolla, salvataggio «come testo»). Ogni byte non ASCII diventa «�» (EF BF BD)
     * e la busta non è più leggibile, ma l'XML è ancora lì, interrotto ogni N byte dalle intestazioni dei blocchi
     * (04 82 03 E8 → 04 � 03 �). Si toglie la busta, si tolgono le intestazioni e si dichiara UTF-8.
     */
    private static function salvage(string $bytes): ?string
    {
        $i = strpos($bytes, '<?xml');
        if ($i === false) {
            $i = stripos($bytes, '<');
        }
        if ($i === false || ! preg_match('/<\/(?:[A-Za-z0-9_]+:)?FatturaElettronica>/', $bytes, $m, PREG_OFFSET_CAPTURE, $i)) {
            return null;
        }
        $xml = substr($bytes, $i, $m[0][1] + strlen($m[0][0]) - $i);
        $R = "\xEF\xBF\xBD";
        // intestazioni dei blocchi: 04 + lunghezza lunga (2 byte, il caso tipico dei blocchi da 1000 o 4096 byte) o corta
        $xml = (string) preg_replace("/\x04{$R}(?:{$R}|[\x00-\x7F]){2}/", '', $xml);
        $xml = (string) preg_replace('/\x04[\x00-\x7F]/', '', $xml);
        $xml = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xml);
        // l'XML ora è ASCII più «�»: valido come UTF-8, qualunque codifica dichiarasse
        $xml = (string) preg_replace('/^(<\?xml[^>]*encoding=)(["\'])[^"\']*\2/', '$1"UTF-8"', $xml);
        if (! mb_check_encoding($xml, 'UTF-8')) {
            $xml = mb_convert_encoding($xml, 'UTF-8', 'Windows-1252');
        }

        return $xml;
    }

    /**
     * Fatture contenute in un XML (una per ogni FatturaElettronicaBody).
     *
     * @return list<array<string, mixed>>
     */
    public static function parse(string $xml): array
    {
        if (strlen($xml) > self::MAX_XML_BYTES) {
            throw AppError::badRequest('invoice_too_large', 'Fattura troppo grande.');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw AppError::badRequest('invoice_invalid', 'Il file contiene costrutti XML non ammessi.');
        }
        $doc = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (! $ok) {
            throw AppError::badRequest('invoice_invalid', 'XML non valido.');
        }
        $xp = new DOMXPath($doc);
        $root = $doc->documentElement;
        if (! $root || $root->localName !== 'FatturaElettronica') {
            throw AppError::badRequest('invoice_invalid', 'Non è una fattura elettronica (manca FatturaElettronica).');
        }
        $q = fn (string $path, ?\DOMNode $ctx = null): ?string => self::text($xp, $path, $ctx ?? $root);

        $seller = self::el($xp, 'FatturaElettronicaHeader/CedentePrestatore', $root);
        $supplierName = $q('DatiAnagrafici/Anagrafica/Denominazione', $seller)
            ?? trim(($q('DatiAnagrafici/Anagrafica/Nome', $seller) ?? '').' '.($q('DatiAnagrafici/Anagrafica/Cognome', $seller) ?? ''));
        $vat = ($q('DatiAnagrafici/IdFiscaleIVA/IdPaese', $seller) ?? '').($q('DatiAnagrafici/IdFiscaleIVA/IdCodice', $seller) ?? '');
        if ($vat === '') {
            $vat = $q('DatiAnagrafici/CodiceFiscale', $seller) ?? '';
        }
        $buyer = self::el($xp, 'FatturaElettronicaHeader/CessionarioCommittente', $root);
        $buyerVat = ($q('DatiAnagrafici/IdFiscaleIVA/IdPaese', $buyer) ?? '').($q('DatiAnagrafici/IdFiscaleIVA/IdCodice', $buyer) ?? '');

        $out = [];
        foreach (self::els($xp, 'FatturaElettronicaBody', $root) as $body) {
            $g = self::el($xp, 'DatiGenerali/DatiGeneraliDocumento', $body);
            $lines = [];
            foreach (self::els($xp, 'DatiBeniServizi/DettaglioLinee', $body) as $l) {
                $lines[] = self::line($xp, $l);
            }
            $out[] = [
                'supplierName' => mb_substr(trim((string) $supplierName) ?: 'Fornitore senza nome', 0, 120),
                'supplierVat' => mb_substr(strtoupper(preg_replace('/\s+/', '', $vat) ?? ''), 0, 30),
                'buyerVat' => strtoupper($buyerVat),
                'docType' => $q('TipoDocumento', $g),
                'number' => mb_substr($q('Numero', $g) ?? '', 0, 40),
                'date' => self::date($q('Data', $g)),
                'currency' => $q('Divisa', $g) ?? 'EUR',
                'total' => self::dec($q('ImportoTotaleDocumento', $g)),
                'lines' => $lines,
            ];
        }
        if ($out === []) {
            throw AppError::badRequest('invoice_invalid', 'La fattura non contiene righe.');
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function line(DOMXPath $xp, DOMElement $l): array
    {
        $q = fn (string $p) => self::text($xp, $p, $l);
        $qty = self::dec($q('Quantita'));
        $unitPrice = self::dec($q('PrezzoUnitario'));
        $total = self::dec($q('PrezzoTotale'));
        $um = $q('UnitaMisura');
        $desc = preg_replace('/\s+/', ' ', trim($q('Descrizione') ?? '')) ?? '';
        $code = null;
        foreach (self::els($xp, 'CodiceArticolo', $l) as $c) {
            $v = self::text($xp, 'CodiceValore', $c);
            if ($v !== null && $v !== '') {
                $code = mb_substr($v, 0, 60);
                break;
            }
        }
        $kind = $q('TipoCessionePrestazione'); // SC sconto, PR premio, AB abbuono, AC spesa accessoria
        // prezzo netto della singola unità: il totale riga comprende sconti e maggiorazioni
        $net = null;
        if ($total !== null && $qty !== null && Dec::of($qty)->gt(Dec::of('0'))) {
            $net = Dec::of($total)->div(Dec::of($qty))->toFixed(6);
        } elseif ($unitPrice !== null) {
            $net = $unitPrice;
        }
        $guess = self::guess($um, $desc);
        $skip = $kind !== null || $net === null || Dec::of($net)->lte(Dec::of('0')) || $desc === '';

        return [
            'n' => (int) ($q('NumeroLinea') ?? 0),
            'code' => $code,
            'description' => mb_substr($desc, 0, 1000),
            'quantity' => $qty,
            'um' => $um !== null ? mb_substr($um, 0, 20) : null,
            'unitPrice' => $unitPrice,
            'netUnitPrice' => $net,
            'total' => $total,
            'vat' => self::dec($q('AliquotaIVA')),
            'kind' => $kind,
            'skip' => $skip,
            ...$guess,
        ];
    }

    /**
     * Modalità di acquisto dedotta da unità di misura e descrizione:
     * KG → al kg, LT → al litro, N/NR/PZ/CF/CT… → a confezione (con il contenuto, se scritto nella descrizione).
     *
     * @return array{mode: string, packageContent: ?string, packageUnit: ?string, pieceWeight: ?array{qty: string, unit: string}}
     */
    public static function guess(?string $um, string $desc): array
    {
        $u = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $um) ?? '');
        $mode = match (true) {
            in_array($u, ['KG', 'KGM', 'KGS', 'KGR', 'CHILOGRAMMI', 'CHILI', 'KILO', 'KILOGRAMMI', 'K'], true) => 'kg',
            in_array($u, ['LT', 'L', 'LTR', 'LITRI', 'LITRO', 'LI'], true) => 'l',
            default => 'conf',
        };
        $content = null;
        $unit = null;
        // «500 gr», «1,5 kg» oppure, all'inverso, «gr.500», «g.500», «Kg. 1», «lt 1» (NUOVO R27)
        $found = preg_match('/(\d+(?:[.,]\d+)?)\s*(KG|KGM|GR|G|ML|CL|LT|L)\b/i', $desc, $m);
        if (! $found && preg_match('/\b(KG|GR|ML|CL|LT|G(?=\.))\s*\.?\s*(\d+(?:[.,]\d+)?)(?![\d.,]*\s*[xX])/i', $desc, $r)) {
            $found = 1;
            $m = [$r[0], $r[2], $r[1]];
        }
        if ($mode === 'conf' && $found) {
            $content = str_replace(',', '.', $m[1]);
            $unit = match (strtoupper($m[2])) {
                'KG', 'KGM' => 'kg',
                'GR', 'G' => 'g',
                'ML' => 'ml',
                'CL' => 'cl',
                default => 'l',
            };
            // "6X1L", "12 x 500 ML": confezione multipla
            if (preg_match('/(\d+)\s*[xX]\s*'.preg_quote($m[0], '/').'/', $desc, $mm) && (int) $mm[1] > 1) {
                $content = Dec::of($content)->times(Dec::of($mm[1]))->toFixed();
            }
            if (! (float) $content) {
                $content = null;
                $unit = null;
            }
        }

        // NUOVO (R31): confezioni a pezzi («Gr90 P48», «GR.90PZ.20», «PZ24»): N pezzi, con il peso del pezzo se scritto.
        // Prima «Gr90 P48» veniva letto come una confezione da 90 g (prezzo al kg 48 volte più alto).
        $pieceWeight = null;
        if ($mode === 'conf' && ! preg_match('/\d\s*[xX]\s*\d+(?:[.,]\d+)?\s*(?:kg|gr|g|ml|cl|lt|l)\b/i', $desc) && ($pc = \App\Support\PackSize::pieces($desc))) {
            $content = (string) $pc['count'];
            $unit = 'pz';
            $pieceWeight = $pc['piece'];
        }

        return ['mode' => $mode, 'packageContent' => $content, 'packageUnit' => $unit, 'pieceWeight' => $pieceWeight];
    }

    private static function el(DOMXPath $xp, string $path, \DOMNode $ctx): ?DOMElement
    {
        $n = self::els($xp, $path, $ctx);

        return $n[0] ?? null;
    }

    /** @return list<DOMElement> */
    private static function els(DOMXPath $xp, string $path, ?\DOMNode $ctx): array
    {
        if ($ctx === null) {
            return [];
        }
        $expr = implode('/', array_map(fn ($s) => "*[local-name()='{$s}']", explode('/', $path)));
        $res = $xp->query($expr, $ctx);
        $out = [];
        if ($res) {
            foreach ($res as $n) {
                if ($n instanceof DOMElement) {
                    $out[] = $n;
                }
            }
        }

        return $out;
    }

    private static function text(DOMXPath $xp, string $path, ?\DOMNode $ctx): ?string
    {
        $e = $ctx ? self::el($xp, $path, $ctx) : null;
        if (! $e) {
            return null;
        }
        $t = trim($e->textContent);

        return $t === '' ? null : $t;
    }

    private static function dec(?string $v): ?string
    {
        if ($v === null || ! preg_match('/^-?\d+(\.\d+)?$/', $v)) {
            return null;
        }

        return Dec::of($v)->toFixed();
    }

    private static function date(?string $v): ?string
    {
        return $v !== null && preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m) ? $m[1] : null;
    }
}
