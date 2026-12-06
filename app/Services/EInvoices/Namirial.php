<?php

declare(strict_types=1);

namespace App\Services\EInvoices;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * NUOVO (D47) — Namirial (LegalSolutionDOC / NamirialArchive): web service SOAP «FatturaPassivaPA».
 * Elenco con GetElectronicInvoices, file con GetFatturaDisinbustata (XML già estratto dal .p7m).
 * Credenziali del locale: codice cliente, password dei servizi (base64Binary: se il cliente ha la «password
 * cifrata» già in base64 la si usa così, altrimenti la si codifica; la prova di collegamento sceglie quella giusta)
 * e codice ufficio (il codice destinatario).
 */
final class Namirial implements Provider
{
    private const NS = 'http://www.2csolution.it/FatturaPassivaPA/V1.0';

    private const DTO = 'http://2csolution.it/FatturaPassivaPA/DTO/V1.0';

    private const WCF = 'http://schemas.datacontract.org/2004/07/FPPA.Wcf.DTO';

    /** Finestra massima per una singola richiesta di elenco. */
    private const WINDOW_DAYS = 31;

    public static function url(): string
    {
        return (string) config('foodcost.einvoice.namirial_url');
    }

    public function test(array $cred, array &$state): string
    {
        $since = new \DateTimeImmutable('-2 days');
        $modes = self::isBase64($cred['password']) ? ['encode', 'raw'] : ['encode'];
        $last = null;
        foreach ($modes as $mode) {
            $state['pwMode'] = $mode;
            try {
                $this->listWindow($cred, $state, $since, new \DateTimeImmutable);

                return 'Codice cliente '.$cred['customerCode'];
            } catch (ProviderError $e) {
                $last = $e;
                if (! $e->auth) {
                    throw $e;
                }
            }
        }
        throw $last ?? new ProviderError('Credenziali Namirial non valide.', auth: true);
    }

    public function list(array $cred, array &$state, \DateTimeImmutable $since): array
    {
        $out = [];
        $now = new \DateTimeImmutable;
        for ($from = $since; $from < $now; $from = $from->modify('+'.self::WINDOW_DAYS.' days')) {
            $to = min($now, $from->modify('+'.self::WINDOW_DAYS.' days'));
            foreach ($this->listWindow($cred, $state, $from, $to) as $item) {
                $out[$item['id']] = $item;
            }
        }

        return array_values($out);
    }

    public function download(array $cred, array &$state, array $item): array
    {
        $body = '<ns:GetFatturaDisinbustata>'
            .'<ns:codiceCliente>'.self::x($cred['customerCode']).'</ns:codiceCliente>'
            .'<ns:passwordServizi>'.self::password($cred, $state).'</ns:passwordServizi>'
            .'<ns:codiceUfficio>'.self::x($cred['officeCode']).'</ns:codiceUfficio>'
            .'<ns:idSdi>'.(int) $item['id'].'</ns:idSdi>'
            .'</ns:GetFatturaDisinbustata>';
        $xp = $this->call('GetFatturaDisinbustata', $body);
        $file = trim((string) $xp->evaluate("string(//*[local-name()='FileFattura'])"));
        $bytes = $file === '' ? false : base64_decode($file, true);
        if ($bytes === false || $bytes === '') {
            throw new ProviderError('Namirial non ha restituito il file della fattura '.$item['name'].'.');
        }
        $name = (string) preg_replace('/\.p7m$/i', '', $item['name'] ?: ('fattura-'.$item['id'].'.xml'));

        return ['name' => $name, 'content' => $bytes];
    }

    /** @return list<array{id: string, name: string, supplier: string}> */
    private function listWindow(array $cred, array &$state, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $body = '<ns:GetElectronicInvoices>'
            .'<ns:auth><w:CustomerCode>'.self::x($cred['customerCode']).'</w:CustomerCode><w:Password>'.self::password($cred, $state).'</w:Password></ns:auth>'
            .'<ns:paramFilter>'
            .'<d:CodiceUfficio>'.self::x($cred['officeCode']).'</d:CodiceUfficio>'
            .'<d:EndDate>'.$to->format('Y-m-d\TH:i:s').'</d:EndDate>'
            .'<d:StartDate>'.$from->format('Y-m-d\T00:00:00').'</d:StartDate>'
            .'</ns:paramFilter>'
            .'</ns:GetElectronicInvoices>';
        $xp = $this->call('GetElectronicInvoices', $body);
        $out = [];
        foreach ($xp->query("//*[local-name()='DatiFattura']") as $node) {
            $get = fn (string $n) => trim((string) $xp->evaluate("string(./*[local-name()='{$n}'])", $node));
            $id = $get('IdSdi');
            if ($id === '' || $id === '0') {
                continue;
            }
            $out[] = ['id' => $id, 'name' => $get('NomeFile') ?: "fattura-{$id}.xml", 'supplier' => $get('MittenteFattura')];
        }

        return $out;
    }

    private function call(string $action, string $body): \DOMXPath
    {
        $env = '<?xml version="1.0" encoding="utf-8"?>'
            .'<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns="'.self::NS.'" xmlns:d="'.self::DTO.'" xmlns:w="'.self::WCF.'">'
            .'<s:Body>'.$body.'</s:Body></s:Envelope>';
        try {
            $res = Http::timeout(60)->withHeaders(['SOAPAction' => '"'.self::NS.'/IFatturaPassivaPA/'.$action.'"'])
                ->withBody($env, 'text/xml; charset=utf-8')->post(self::url());
        } catch (ConnectionException) {
            throw new ProviderError('Namirial non risponde in questo momento.', retry: true);
        }
        $dom = new \DOMDocument;
        $ok = trim($res->body()) !== '' && @$dom->loadXML($res->body(), LIBXML_NONET | LIBXML_NOCDATA);
        if (! $ok) {
            throw new ProviderError('Risposta non valida da Namirial (HTTP '.$res->status().').', retry: $res->serverError());
        }
        $xp = new \DOMXPath($dom);
        $fault = trim((string) $xp->evaluate("string(//*[local-name()='Fault']/*[local-name()='faultstring'])"));
        if ($fault !== '' || $res->failed()) {
            $msg = $fault !== '' ? $fault : 'HTTP '.$res->status();
            $auth = (bool) preg_match('/password|credenzial|autentic|autorizz|cliente|login|unauthori/i', $msg);
            throw new ProviderError($auth ? 'Credenziali Namirial non valide ('.mb_substr($msg, 0, 160).').' : 'Errore Namirial: '.mb_substr($msg, 0, 200), auth: $auth);
        }

        return $xp;
    }

    private static function password(array $cred, array $state): string
    {
        $pw = (string) $cred['password'];

        return ($state['pwMode'] ?? 'encode') === 'raw' && self::isBase64($pw) ? $pw : base64_encode($pw);
    }

    private static function isBase64(string $s): bool
    {
        return strlen($s) >= 8 && strlen($s) % 4 === 0 && (bool) preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $s) && base64_decode($s, true) !== false;
    }

    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
