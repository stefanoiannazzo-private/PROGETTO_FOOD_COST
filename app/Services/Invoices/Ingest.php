<?php

declare(strict_types=1);

namespace App\Services\Invoices;

use App\Support\AppError;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D47) — trasforma un file di fattura elettronica (XML, P7M o ZIP) in bozze di Importazioni.
 * Usato dal caricamento a mano e dalla ricezione automatica dai provider. Una fattura già registrata
 * (stesso fornitore, numero e data) è un doppione; una bozza già presente viene ripresa.
 */
final class Ingest
{
    /** @return array{created: list<string>, duplicates: list<array>, errors: list<array>} */
    public static function file(string $cid, ?string $userId, string $name, string $content, ?string $source = null): array
    {
        $created = [];
        $duplicates = [];
        $errors = [];
        foreach (FatturaPA::extract($content, $name) as $doc) {
            if (isset($doc['error'])) {
                $errors[] = ['file' => $doc['name'], 'message' => $doc['error']];

                continue;
            }
            try {
                $invoices = FatturaPA::parse($doc['xml']);
            } catch (AppError $e) {
                $errors[] = ['file' => $doc['name'], 'message' => $e->getMessage()];

                continue;
            }
            foreach ($invoices as $inv) {
                $dup = DB::table('supplier_invoices')->where('company_id', $cid)->where('supplier_vat', $inv['supplierVat'])
                    ->where('number', $inv['number'])->where('invoice_date', $inv['date'])->first(['id', 'status']);
                if ($dup && $dup->status === 'applied') {
                    $duplicates[] = ['file' => $doc['name'], 'supplier' => $inv['supplierName'], 'number' => $inv['number'], 'date' => $inv['date'], 'id' => $dup->id];

                    continue;
                }
                if ($dup) {
                    $created[] = $dup->id; // bozza già presente: la riprendiamo

                    continue;
                }
                $id = (string) Str::uuid();
                DB::table('supplier_invoices')->insert([
                    'id' => $id,
                    'company_id' => $cid,
                    'status' => 'draft',
                    'supplier_name' => $inv['supplierName'],
                    'supplier_vat' => $inv['supplierVat'],
                    'doc_type' => $inv['docType'],
                    'number' => $inv['number'],
                    'invoice_date' => $inv['date'],
                    'total_amount' => $inv['total'],
                    'original_name' => $doc['name'],
                    'source' => $source,
                    'sha256' => hash('sha256', $doc['xml']),
                    'xml' => $doc['xml'],
                    'lines' => json_encode($inv['lines'], JSON_UNESCAPED_UNICODE),
                    'created_by' => $userId,
                    'created_at' => Clock::now(),
                ]);
                $created[] = $id;
            }
        }

        return ['created' => array_values(array_unique($created)), 'duplicates' => $duplicates, 'errors' => $errors];
    }
}
