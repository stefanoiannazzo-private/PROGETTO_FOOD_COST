<?php

namespace Tests\Feature;

use App\Services\Invoices\FatturaPA;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\ApiClient;
use Tests\ApiResponse;
use Tests\TestCase;
use ZipArchive;

/** NUOVO — Fatture XML dei fornitori: lettura (XML, P7M, ZIP), abbinamento riga per riga, prezzi, memoria, doppioni. */
class SupplierInvoicesTest extends TestCase
{
    private ApiClient $a;

    private string $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Trattoria Fatture');
        $this->addMember($this->company, $this->createUser('admin@fat.test', 'Admin'), 'admin');
        $this->addMember($this->company, $this->createUser('op@fat.test', 'Op'), 'operator');
        $this->a = $this->loginAs('admin@fat.test');
    }

    private static function xml(string $number = 'FT/1234', string $date = '2026-11-10'): string
    {
        $x = (string) file_get_contents(base_path('tests/fixtures/invoices/IT01234567890_00001.xml'));

        return str_replace(['<Numero>FT/1234</Numero>', '<Data>2026-11-10</Data>'], ["<Numero>{$number}</Numero>", "<Data>{$date}</Data>"], $x);
    }

    /** Busta CAdES (.p7m, DER) creata al volo con un certificato di prova. */
    private static function p7m(string $xml): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Prova'], $key), null, $key, 1);
        $in = tempnam(sys_get_temp_dir(), 'in');
        $out = tempnam(sys_get_temp_dir(), 'out');
        file_put_contents($in, $xml);
        openssl_cms_sign($in, $out, $cert, $key, [], OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER);
        $der = (string) file_get_contents($out);
        @unlink($in);
        @unlink($out);

        return $der;
    }

    private function upload(array $files, ?ApiClient $c = null): ApiResponse
    {
        $up = [];
        foreach ($files as $name => $content) {
            $tmp = tempnam(sys_get_temp_dir(), 'fat');
            file_put_contents($tmp, $content);
            $up[] = new UploadedFile($tmp, $name, 'application/octet-stream', null, true);
        }

        return ($c ?? $this->a)->request('POST', '/api/supplier-invoices', null, true, null, ['files' => $up]);
    }

    public function test_legge_righe_sconti_e_modalita(): void
    {
        $inv = FatturaPA::parse(self::xml())[0];
        $this->assertSame('Caseificio Esempio S.r.l.', $inv['supplierName']);
        $this->assertSame('IT01234567890', $inv['supplierVat']);
        $this->assertSame('FT/1234', $inv['number']);
        $this->assertSame('2026-11-10', $inv['date']);
        [$moz, $passata, $olio, $acqua, $trasporto, $sconto] = $inv['lines'];
        // 36 € / 5 kg = 7,20 €/kg (sconto di riga del 10% compreso)
        $this->assertSame('kg', $moz['mode']);
        $this->assertSame('7.2', rtrim(rtrim($moz['netUnitPrice'], '0'), '.'));
        $this->assertSame('MOZ01', $moz['code']);
        $this->assertSame(['conf', '700', 'g'], [$passata['mode'], $passata['packageContent'], $passata['packageUnit']]);
        $this->assertSame('l', $olio['mode']);
        $this->assertSame(['conf', '9', 'l'], [$acqua['mode'], $acqua['packageContent'], $acqua['packageUnit']]);
        $this->assertFalse($trasporto['skip']);
        $this->assertTrue($sconto['skip']);
    }

    public function test_p7m_base64_zip_e_file_non_validi(): void
    {
        $xml = self::xml();
        $der = self::p7m($xml);
        $this->assertStringContainsString('FT/1234', (string) FatturaPA::toXml($der));
        $this->assertStringContainsString('FT/1234', (string) FatturaPA::toXml(chunk_split(base64_encode($der))));
        // lettura DER senza OpenSSL (come fallback)
        $m = new \ReflectionMethod(FatturaPA::class, 'derContent');
        $this->assertStringContainsString('<Numero>FT/1234</Numero>', (string) $m->invoke(null, $der));

        $tmp = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('IT01234567890_A1.xml.p7m', self::p7m(self::xml('A1')));
        $zip->addFromString('IT01234567890_A2.xml', self::xml('A2'));
        $zip->addFromString('IT01234567890_A2_MT_001.xml', '<Metadati/>');
        $zip->addFromString('leggimi.txt', 'ciao');
        $zip->close();
        $r = $this->ok($this->upload(['fatture.zip' => file_get_contents($tmp), 'rotto.xml' => '<ciao/>']));
        @unlink($tmp);
        $this->assertCount(2, $r['created']);
        $this->assertCount(1, $r['errors']);
        $this->assertSame('rotto.xml', $r['errors'][0]['file']);

        // file dei metadati SDI caricato da solo: messaggio chiaro con il nome della fattura da caricare
        $meta = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><ns3:FileMetadati xmlns:ns3="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fattura/messaggi/v1.0" versione="1.0"><IdentificativoSdI>1</IdentificativoSdI><NomeFile>IT00433490422_32MT0.XML.P7M</NomeFile></ns3:FileMetadati>';
        foreach (['fattura_russo.xml', 'IT00433490422_32MT0_MT_001.xml'] as $n) {
            $r = $this->ok($this->upload([$n => $meta]));
            $this->assertSame([], $r['created']);
            $this->assertStringContainsString('metadati dello SDI', $r['errors'][0]['message']);
            $this->assertStringContainsString('IT00433490422_32MT0.XML.P7M', $r['errors'][0]['message']);
        }

        // DOCTYPE/ENTITY rifiutati
        $this->expectException(\App\Support\AppError::class);
        FatturaPA::parse('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><FatturaElettronica>&e;</FatturaElettronica>');
    }

    /** NUOVO (R27) — .p7m a lunghezza indefinita in blocchi, XML windows-1252, e lo stesso file danneggiato «come testo». */
    public function test_p7m_a_blocchi_e_p7m_danneggiato(): void
    {
        $dir = base_path('tests/fixtures/invoices/');
        $der = (string) file_get_contents($dir.'firmata_streaming_cp1252.xml.p7m');
        $m = new \ReflectionMethod(FatturaPA::class, 'derContent');
        $xml = (string) $m->invoke(null, $der);
        $this->assertStringContainsString('<Numero>FT/1252</Numero>', $xml);
        $this->assertStringNotContainsString("\x04", $xml, 'le intestazioni dei blocchi non restano nel testo');
        $inv = FatturaPA::parse((string) FatturaPA::toXml($der))[0];
        $this->assertSame('FT/1252', $inv['number']);
        $this->assertCount(6, $inv['lines']);

        // stesso file passato da un programma che l'ha trattato come testo: ogni byte non ASCII è diventato «�»
        $bad = (string) file_get_contents($dir.'danneggiata_come_testo.xml.p7m');
        $this->assertStringContainsString("\xEF\xBF\xBD", $bad);
        $this->assertNull($m->invoke(null, $bad), 'la busta non è più leggibile, ma non deve dare errori');
        $res = FatturaPA::extract($bad, 'danneggiata.xml.p7m');
        $this->assertArrayHasKey('xml', $res[0]);
        $inv = FatturaPA::parse($res[0]['xml'])[0];
        $this->assertSame('FT/1252', $inv['number']);
        $this->assertSame('Caseificio Esempio S.r.l.', $inv['supplierName']);
        $this->assertCount(6, $inv['lines']);
        $this->assertSame('MOZZ. FIORDILATTE FILONE LOTTO 4455', $inv['lines'][0]['description']);

        // caricata davvero (XML windows-1252 con «à»): niente «Errore interno», l'XML si salva in UTF-8
        $r = $this->ok($this->upload(['IT01234567890_cp1252.xml.p7m' => $der, 'danneggiata.xml.p7m' => $bad]));
        $this->assertSame([], $r['errors']);
        $saved = DB::table('supplier_invoices')->where('company_id', $this->company)->where('number', 'FT/1252')->value('xml');
        $this->assertStringContainsString('encoding="UTF-8"', (string) $saved);
        $this->assertStringContainsString('Qtà verificata', (string) $saved);

        // formati scritti «al contrario» nella descrizione
        $this->assertSame(['conf', '500', 'g'], array_values(array_slice(FatturaPA::guess('NR', 'AGNOLOTTO ATM gr.500'), 0, 3)));
        $this->assertSame(['conf', '500', 'g'], array_values(array_slice(FatturaPA::guess('NR', 'TORTELLINO ATM g.500'), 0, 3)));
        $this->assertSame(['conf', '500', 'g'], array_values(array_slice(FatturaPA::guess('NR', 'GNOCCHI VIOLA ATM gr. 500'), 0, 3)));
        $this->assertSame(['conf', '1', 'kg'], array_values(array_slice(FatturaPA::guess('NR', 'RAVIOLO ATM Kg. 1'), 0, 3)));

        // NUOVO (R31): confezioni a pezzi con le sigle dei distributori
        $pz = fn (string $d) => [FatturaPA::guess('NR', $d)['packageContent'], FatturaPA::guess('NR', $d)['packageUnit'], FatturaPA::guess('NR', $d)['pieceWeight']];
        $this->assertSame(['48', 'pz', ['qty' => '90', 'unit' => 'g']], $pz('Rdb Sup.alb.melange Gr90 P48'));
        $this->assertSame(['20', 'pz', ['qty' => '90', 'unit' => 'g']], $pz('DLF TULIPANO CIOCC. GR.90PZ.20'));
        $this->assertSame(['20', 'pz', ['qty' => '90', 'unit' => 'g']], $pz('Dlf Tulipano Cioc.biancop20G90'));
        $this->assertSame(['56', 'pz', ['qty' => '80', 'unit' => 'g']], $pz('Dlf Croiss.integr.top G80 P56'));
        $this->assertSame(['24', 'pz', null], $pz('MAXBON PISTACCHIO PZ.24'));
        $this->assertSame(['144', 'pz', null], $pz('ASCIUG. PIEG. Z BLISS 2V 144 PZ'));
        $this->assertSame(['9', 'l', null], $pz('ACQUA NATURALE 6X1,5L'));
        $this->assertSame(['250', 'pz', null], $pz('Tov. Carta Paglia 30X40 250 Pz')); // «30X40» è la misura, non una multipla // le multiple «6X1,5L» restano come prima
        $this->assertSame(['700', 'g', null], $pz('PASSATA DI POMODORO 700G'));
    }

    /** Fattura con righe di merce: [codice, descrizione, quantità, UM, prezzo, sconto%]. */
    private static function xmlLines(string $number, string $date, array $rows): string
    {
        $x = self::xml($number, $date);
        $body = '';
        foreach ($rows as $i => [$code, $desc, $qty, $um, $price, $disc]) {
            $tot = number_format((float) $qty * (float) $price * (1 - $disc / 100), 2, '.', '');
            $body .= '<DettaglioLinee><NumeroLinea>'.($i + 1).'</NumeroLinea><CodiceArticolo><CodiceTipo>INTERNO</CodiceTipo><CodiceValore>'.$code.'</CodiceValore></CodiceArticolo>'
                ."<Descrizione>{$desc}</Descrizione><Quantita>{$qty}</Quantita><UnitaMisura>{$um}</UnitaMisura><PrezzoUnitario>{$price}</PrezzoUnitario>"
                .($disc ? "<ScontoMaggiorazione><Tipo>SC</Tipo><Percentuale>{$disc}</Percentuale></ScontoMaggiorazione>" : '')
                ."<PrezzoTotale>{$tot}</PrezzoTotale><AliquotaIVA>10.00</AliquotaIVA></DettaglioLinee>";
        }

        return (string) preg_replace('#<DatiBeniServizi>.*?(<DatiRiepilogo>)#s', '<DatiBeniServizi>'.$body.'$1', $x, 1);
    }

    /** NUOVO (R28) — omaggi: mai un prezzo a zero; prodotto esistente → ignorato, nuovo → creato senza prezzo e completato dalla fattura dopo. */
    public function test_omaggi(): void
    {
        $plin = $this->ok($this->a->post('/api/ingredients', [
            'name' => 'Plin Della Tradizione Atm Gr.500', 'category' => 'Pasta fresca', 'supplier' => 'Caseificio Esempio S.r.l.', 'purchaseUnit' => 'confezione', 'packageContent' => '500', 'packageUnit' => 'g', 'usageUnit' => 'g',
        ]))['id'];
        $id = $this->ok($this->upload(['f.xml' => self::xmlLines('OM/1', '2026-11-30', [
            ['A1', 'AGNOLOTTO CON FASSONA ATM gr.500', '5', 'NR', '6.45', 0],     // 1 pagato
            ['A1', 'AGNOLOTTO CON FASSONA ATM gr.500', '1', 'NR', '6.45', 100],   // 2 omaggio dello stesso articolo
            ['P1', 'PLIN DELLA TRADIZIONE ATM gr.500', '1', 'NR', '6.45', 100],   // 3 omaggio di un prodotto in anagrafica
            ['R1', 'RAVIOLO DI MAGRO ATM gr.500', '1', 'NR', '0.00', 0],          // 4 omaggio di un prodotto nuovo
            ['G1', 'GRISSINI OMAGGIO CLIENTE gr.250', '2', 'NR', '1.20', 0],      // 5 dicitura «omaggio»
        ])]))['created'][0];
        $inv = $this->ok($this->a->get("/api/supplier-invoices/{$id}"));
        $sg = array_map(fn ($l) => $l['suggestion'], $inv['lines']);
        $this->assertSame('new', $inv['lines'][0]['suggestion']['action'], 'nuovo, con la categoria proposta (D46)');
        $this->assertSame(['ignore', true], [$sg[1]['action'], $sg[1]['free']]);
        $this->assertSame(['ignore', true, $plin], [$sg[2]['action'], $sg[2]['free'], $sg[2]['ingredientId']]);
        $this->assertSame(['new', true], [$sg[3]['action'], $sg[3]['free']]);
        $this->assertSame(['new', true], [$sg[4]['action'], $sg[4]['free']]);

        $r = $this->ok($this->a->post("/api/supplier-invoices/{$id}/confirm", ['lines' => [
            ['n' => 1, 'action' => 'new', 'name' => 'Agnolotto fassona', 'category' => 'Pasta fresca', 'mode' => 'conf', 'packageContent' => '500', 'packageUnit' => 'g'],
            ['n' => 2, 'action' => 'ignore', 'remember' => true],
            ['n' => 3, 'action' => 'existing', 'ingredientId' => $plin, 'mode' => 'conf', 'packageContent' => '500', 'packageUnit' => 'g'], // prima: «non ha un prezzo»
            ['n' => 4, 'action' => 'new', 'name' => 'Raviolo di magro', 'category' => 'Pasta fresca', 'mode' => 'conf', 'packageContent' => '500', 'packageUnit' => 'g'],
            ['n' => 5, 'action' => 'new', 'name' => 'Grissini', 'category' => 'Pane', 'mode' => 'conf', 'packageContent' => '250', 'packageUnit' => 'g'],
        ]]));
        $this->assertSame([3, 1, 2], [$r['created'], $r['prices'], $r['ignored']]);
        $this->assertSame(['Raviolo di magro', 'Grissini'], $r['withoutPrice']);
        $this->assertSame(0, DB::table('ingredient_prices')->where('ingredient_id', $plin)->count(), 'nessun prezzo a zero sul prodotto esistente');
        $raviolo = DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Raviolo di magro')->value('id');
        $this->assertSame(0, DB::table('ingredient_prices')->where('ingredient_id', $raviolo)->count());
        // l'omaggio non ha sovrascritto l'abbinamento dell'articolo pagato
        $this->assertSame('product', DB::table('invoice_line_maps')->where('company_id', $this->company)->where('match_key', 'c:a1')->value('action'));

        // fattura successiva: agnolotto e raviolo pagati → riconosciuti, il raviolo prende finalmente il prezzo
        $id2 = $this->ok($this->upload(['g.xml' => self::xmlLines('OM/2', '2026-12-05', [
            ['A1', 'AGNOLOTTO CON FASSONA ATM gr.500', '5', 'NR', '6.60', 0],
            ['R1', 'RAVIOLO DI MAGRO ATM gr.500', '3', 'NR', '5.90', 0],
        ])]))['created'][0];
        $inv2 = $this->ok($this->a->get("/api/supplier-invoices/{$id2}"));
        $this->assertSame(['existing', true, $raviolo], [$inv2['lines'][1]['suggestion']['action'], $inv2['lines'][1]['suggestion']['remembered'], $inv2['lines'][1]['suggestion']['ingredientId']]);
        $this->assertSame('existing', $inv2['lines'][0]['suggestion']['action']);
        $this->ok($this->a->post("/api/supplier-invoices/{$id2}/confirm", ['lines' => array_map(fn ($l) => ['n' => $l['n'], 'action' => 'existing'] + array_filter($l['suggestion'], fn ($k) => in_array($k, ['ingredientId', 'mode', 'packageContent', 'packageUnit', 'purchaseUnit'], true), ARRAY_FILTER_USE_KEY), $inv2['lines'])]));
        $this->assertSame('5.900000', DB::table('ingredient_prices')->where('ingredient_id', $raviolo)->value('package_price'));
    }

    public function test_conferma_crea_prodotti_prezzi_e_ricorda_gli_abbinamenti(): void
    {
        $esistente = $this->ok($this->a->post('/api/ingredients', [
            'name' => 'Olio extravergine', 'category' => 'Condimenti', 'supplier' => 'Altro', 'purchaseUnit' => 'litro', 'packageContent' => '1', 'packageUnit' => 'l', 'usageUnit' => 'ml',
        ]))['id'];
        $id = $this->ok($this->upload(['f.xml' => self::xml()]))['created'][0];
        $inv = $this->ok($this->a->get("/api/supplier-invoices/{$id}"));
        $this->assertCount(6, $inv['lines']);
        $this->assertSame('ignore', $inv['lines'][5]['suggestion']['action']);

        // categoria mancante e confezione senza contenuto: errori per riga, nulla viene scritto
        $bad = $this->a->post("/api/supplier-invoices/{$id}/confirm", ['lines' => [
            ['n' => 1, 'action' => 'new', 'name' => 'Mozzarella fiordilatte', 'mode' => 'kg'],
            ['n' => 2, 'action' => 'new', 'name' => 'Passata', 'category' => 'Conserve', 'mode' => 'conf'],
        ]]);
        $this->assertSame(422, $bad->status);
        $f = $bad->body['error']['details']['fields'];
        $this->assertArrayHasKey('line1.category', $f);
        $this->assertArrayHasKey('line2.packageContent', $f);
        $this->assertArrayHasKey('line3', $f);
        $this->assertSame(0, DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Passata')->count());

        // a peso su un prodotto registrato a litri: incompatibile
        $bad = $this->a->post("/api/supplier-invoices/{$id}/confirm", ['lines' => [
            ['n' => 3, 'action' => 'existing', 'ingredientId' => $esistente, 'mode' => 'kg'],
        ]]);
        $this->assertStringContainsString('a volume', $bad->body['error']['details']['fields']['line3.mode']);

        $r = $this->ok($this->a->post("/api/supplier-invoices/{$id}/confirm", ['lines' => [
            ['n' => 1, 'action' => 'new', 'name' => 'Mozzarella fiordilatte', 'category' => 'Latticini', 'mode' => 'kg'],
            ['n' => 2, 'action' => 'new', 'name' => 'Passata di pomodoro', 'category' => 'Conserve', 'mode' => 'conf', 'packageContent' => '700', 'packageUnit' => 'g', 'purchaseUnit' => 'bottiglia'],
            ['n' => 3, 'action' => 'existing', 'ingredientId' => $esistente, 'mode' => 'l'],
            ['n' => 4, 'action' => 'ignore'],
            ['n' => 5, 'action' => 'ignore'],
            ['n' => 6, 'action' => 'ignore'],
        ]]));
        $this->assertSame([2, 3, 3, 0], [$r['created'], $r['prices'], $r['ignored'], $r['skipped']]);

        $moz = DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Mozzarella fiordilatte')->first();
        $this->assertSame(['Latticini', 'Caseificio Esempio S.r.l.', 'kg', 'kg', 'g'], [$moz->category, $moz->supplier, $moz->purchase_unit, $moz->package_unit, $moz->usage_unit]);
        $p = DB::table('ingredient_prices')->where('ingredient_id', $moz->id)->first();
        $this->assertSame('7.2', rtrim(rtrim((string) $p->package_price, '0'), '.'));
        $this->assertSame('2026-11-10', substr((string) $p->valid_from, 0, 10));
        $this->assertStringContainsString('Fattura FT/1234', $p->source);
        $pas = DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Passata di pomodoro')->first();
        $this->assertSame(['bottiglia', '700', 'g'], [$pas->purchase_unit, rtrim(rtrim((string) $pas->package_content, '0'), '.'), $pas->package_unit]);
        $this->assertSame(1, DB::table('ingredient_prices')->where('ingredient_id', $esistente)->count());
        // avviso sul prodotto già esistente, con la fattura come fonte; prezzo collegato alla fattura
        $ch = $this->ok($this->a->get("/api/ingredients/{$esistente}"))['changes'];
        $this->assertStringContainsString('primo prezzo 9,50 € al litro', $ch[0]['lines'][0]);
        $this->assertStringContainsString('Fattura FT/1234 del 10/11/2026 · Caseificio Esempio S.r.l.', $ch[0]['source']);
        $this->assertSame($id, DB::table('ingredient_prices')->where('ingredient_id', $esistente)->value('supplier_invoice_id'));

        // stessa fattura di nuovo: già importata
        $again = $this->ok($this->upload(['f.xml' => self::xml()]));
        $this->assertSame([], $again['created']);
        $this->assertSame('FT/1234', $again['duplicates'][0]['number']);
        $this->assertSame(409, $this->a->post("/api/supplier-invoices/{$id}/confirm", ['lines' => []])->status);

        // fattura successiva dello stesso fornitore: le righe sono riconosciute
        $id2 = $this->ok($this->upload(['g.xml' => self::xml('FT/1300', '2026-11-20')]))['created'][0];
        $s = array_column($this->ok($this->a->get("/api/supplier-invoices/{$id2}"))['lines'], 'suggestion', 'n');
        $this->assertSame(['existing', $moz->id, 'kg', true], [$s[1]['action'], $s[1]['ingredientId'], $s[1]['mode'], $s[1]['remembered']]);
        $this->assertSame(['existing', '700', 'g'], [$s[2]['action'], $s[2]['packageContent'], $s[2]['packageUnit']]);
        $this->assertSame(['ignore', true], [$s[4]['action'], $s[4]['remembered']]);

        // bozza scartabile, fattura importata no
        $this->ok($this->a->request("DELETE", "/api/supplier-invoices/{$id2}"));
        $this->assertSame(409, $this->a->request("DELETE", "/api/supplier-invoices/{$id}")->status);
        $this->assertCount(1, $this->ok($this->a->get('/api/supplier-invoices'))['data']);
        $this->assertStringContainsString('FatturaElettronica', $this->a->get("/api/supplier-invoices/{$id}/file")->raw->getContent());
    }

    /** NUOVO: nuovo prodotto a confezione «a pezzi» → serve quanto pesa o contiene un pezzo. */
    public function test_confezione_a_pezzi_chiede_il_peso_del_pezzo(): void
    {
        $id = $this->ok($this->upload(['f.xml' => self::xml()]))['created'][0];
        $base = ['n' => 2, 'action' => 'new', 'name' => 'Passata in bottiglia', 'category' => 'Conserve', 'mode' => 'conf', 'packageContent' => '6', 'packageUnit' => 'pz', 'purchaseUnit' => 'cartone'];
        $ignore = array_map(fn ($n) => ['n' => $n, 'action' => 'ignore'], [1, 3, 4, 5, 6]);
        $bad = $this->a->post("/api/supplier-invoices/{$id}/confirm", ['lines' => [$base, ...$ignore]]);
        $this->assertSame(422, $bad->status);
        $this->assertArrayHasKey('line2.pieceSize', $bad->body['error']['details']['fields']);
        $this->ok($this->a->post("/api/supplier-invoices/{$id}/confirm", ['lines' => [[...$base, 'pieceSize' => '700', 'pieceUnit' => 'ml'], ...$ignore]]));
        $ing = DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Passata in bottiglia')->first();
        $this->assertSame(['pz', '0.700000', '1.000000'], [$ing->package_unit, $ing->unit_weight_kg, $ing->density_kg_per_l]);
    }

    public function test_permessi_e_isolamento(): void
    {
        $this->assertSame(403, $this->upload(['f.xml' => self::xml()], $this->loginAs('op@fat.test'))->status);
        $id = $this->ok($this->upload(['f.xml' => self::xml()]))['created'][0];
        $other = $this->createCompany('Altra');
        $this->addMember($other, $this->createUser('x@altra.test', 'X'), 'admin');
        $this->assertSame(404, $this->loginAs('x@altra.test')->get("/api/supplier-invoices/{$id}")->status);
    }

    /** NUOVO (D46) — importazione rapida: righe sicure registrate subito, righe dubbie in sospeso finché non le confermi. */
    public function test_importazione_rapida(): void
    {
        $mozz = $this->ok($this->a->post('/api/ingredients', ['name' => 'Mozzarella fiordilatte', 'category' => 'Latte e derivati', 'supplier' => 'Altro fornitore',
            'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g', 'initialPrice' => ['packagePrice' => '7', 'validFrom' => '2026-11-01']]))['id'];
        $ids = $this->ok($this->upload([
            'a.xml' => self::xmlLines('Q/1', '2026-11-20', [
                ['M1', 'MOZZARELLA FIORDILATTE', '10', 'KG', '7.20', 0],   // esistente, prezzo +3%
                ['B1', 'BURRATA 125 GR', '4', 'NR', '1.50', 0],             // nuovo, latticini, 125 g
                ['X1', 'ARTICOLO MISTERIOSO', '1', 'NR', '5', 0],           // categoria sconosciuta e peso mancante → in sospeso
                ['G1', 'GUANCIALE STAGIONATO', '2', 'KG', '15', 0],         // nuovo, salumi (categoria del catalogo)
            ]),
            'b.xml' => self::xmlLines('Q/2', '2026-11-27', [
                ['M1', 'MOZZARELLA FIORDILATTE', '5', 'KG', '12', 0],       // +67% → in sospeso
            ]),
        ]))['created'];
        $plan = $this->ok($this->a->post('/api/supplier-invoices/quick/plan', ['ids' => $ids]));
        $this->assertSame(['invoices' => 2, 'prices' => 1, 'new' => 2, 'ignored' => 0, 'free' => 0, 'held' => 2], $plan['summary']);
        $reasons = array_merge(...array_map(fn ($h) => $h['reasons'], $plan['held']));
        $this->assertContains('categoria non riconosciuta', $reasons);
        $this->assertContains('manca il peso del pezzo', $reasons);
        $this->assertTrue((bool) array_filter($reasons, fn ($r) => str_starts_with($r, 'prezzo +')), json_encode($reasons));

        $r = $this->ok($this->a->post('/api/supplier-invoices/quick/apply', ['ids' => $ids]));
        $this->assertSame([2, 2, 3, 2], [$r['invoices'], $r['created'], $r['prices'], $r['held']]);
        $burrata = \Illuminate\Support\Facades\DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Burrata 125 Gr')->first();
        $this->assertSame(['Latte e derivati', '125', 'g'], [$burrata->category, \App\Domain\Costing\Dec::of($burrata->package_content)->toFixed(), $burrata->package_unit]);
        $this->assertSame('Salumi', \Illuminate\Support\Facades\DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Guanciale Stagionato')->value('category'));
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('ingredients')->where('company_id', $this->company)->where('name', 'like', 'Articolo%')->count(), 'riga in sospeso non registrata');
        $this->assertSame(['2026-11-20'], \Illuminate\Support\Facades\DB::table('ingredient_prices')->where('ingredient_id', $mozz)->where('valid_from', '>', '2026-11-01')->pluck('valid_from')->all());

        $list = collect($this->ok($this->a->get('/api/supplier-invoices'))['data'])->keyBy('number');
        $this->assertSame(['partial', 1], [$list['Q/1']['status'], $list['Q/1']['held']]);
        $inv = $this->ok($this->a->get("/api/supplier-invoices/{$list['Q/2']['id']}"));
        $this->assertCount(1, $inv['lines']);
        $this->assertStringStartsWith('prezzo +', $inv['lines'][0]['heldReasons'][0]);
        // confermo il prezzo in sospeso: la fattura diventa importata e il riepilogo si somma
        $this->ok($this->a->post("/api/supplier-invoices/{$list['Q/2']['id']}/confirm", ['lines' => [['n' => 1, 'action' => 'existing', 'ingredientId' => $mozz, 'mode' => 'kg']]]));
        $this->assertSame('applied', \Illuminate\Support\Facades\DB::table('supplier_invoices')->where('id', $list['Q/2']['id'])->value('status'));
        $q1 = $this->ok($this->a->get("/api/supplier-invoices/{$list['Q/1']['id']}"));
        $this->assertSame(['Da classificare', 'new'], [$q1['lines'][0]['suggestion']['category'], $q1['lines'][0]['suggestion']['action']]);
        $this->ok($this->a->post("/api/supplier-invoices/{$list['Q/1']['id']}/confirm", ['lines' => [['n' => 3, 'action' => 'ignore']]]));
        $s = json_decode((string) \Illuminate\Support\Facades\DB::table('supplier_invoices')->where('id', $list['Q/1']['id'])->value('summary'), true);
        $this->assertSame([2, 3, 1], [$s['created'], $s['prices'], $s['ignored']]);
        // una seconda importazione rapida non ritocca le fatture già importate
        $this->assertSame(0, $this->ok($this->a->post('/api/supplier-invoices/quick/plan', ['ids' => $ids]))['summary']['invoices']);
        // modifica a blocchi della categoria
        $two = \Illuminate\Support\Facades\DB::table('ingredients')->where('company_id', $this->company)->whereIn('name', ['Burrata 125 Gr', 'Guanciale Stagionato'])->pluck('id')->all();
        $this->assertSame(422, $this->a->post('/api/ingredients/bulk', ['ids' => $two])->status);
        $this->assertSame(403, $this->loginAs('op@fat.test')->post('/api/ingredients/bulk', ['ids' => $two, 'category' => 'Prova'])->status);
        $this->assertSame(2, $this->ok($this->a->post('/api/ingredients/bulk', ['ids' => $two, 'category' => 'Banco frigo']))['updated']);
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('ingredients')->whereIn('id', $two)->where('category', 'Banco frigo')->count());
    }

    /** NUOVO (D53) — fattura «Da controllare»: «Importa prezzi» forzato e «Scarta tutta la fattura». */
    public function test_fattura_da_controllare_forza_o_scarta(): void
    {
        $DB = \Illuminate\Support\Facades\DB::class;
        $mk = fn (string $num, string $prod) => $this->ok($this->upload([$num.'.xml' => self::xmlLines($num, '2026-11-20', [
            ['B'.$num, $prod, '4', 'NR', '1.50', 0],              // nuovo, sicuro
            ['X'.$num, 'ARTICOLO MISTERIOSO '.$num, '1', 'NR', '5', 0], // in sospeso (categoria e peso)
        ])]))['created'][0];

        // 1) forzato: la riga in sospeso, lasciata incompleta, entra con «Da completare»
        $a = $mk('F/1', 'BURRATA 125 GR');
        $this->ok($this->a->post('/api/supplier-invoices/quick/apply', ['ids' => [$a]]));
        $this->assertSame('partial', $DB::table('supplier_invoices')->where('id', $a)->value('status'));
        $this->assertSame(422, $this->a->post("/api/supplier-invoices/{$a}/confirm", ['lines' => [['n' => 2, 'action' => 'new', 'name' => 'Articolo misterioso F/1']]])->status);
        $r = $this->ok($this->a->post("/api/supplier-invoices/{$a}/confirm", ['lines' => [['n' => 2, 'action' => 'new', 'name' => 'Articolo misterioso F/1']], 'force' => true]));
        $this->assertSame('applied', $DB::table('supplier_invoices')->where('id', $a)->value('status'));
        $art = $DB::table('ingredients')->where('company_id', $this->company)->where('name', 'like', 'Articolo%')->first();
        $this->assertNotNull($art);
        $this->assertNotEmpty(json_decode((string) $art->review_notes, true), 'segnato «Da completare»');
        $this->assertNotEmpty($r['flagged']);

        // 2) scarta tutta la fattura: via prezzi e prodotti nati da lei (archiviati), fattura eliminata
        $b = $mk('F/2', 'STRACCIATELLA 250 GR');
        $this->ok($this->a->post('/api/supplier-invoices/quick/apply', ['ids' => [$b]]));
        $burrata = $DB::table('ingredients')->where('company_id', $this->company)->whereNull('archived_at')->where('name', 'Stracciatella 250 Gr')->value('id');
        $this->assertNotNull($burrata);
        $this->assertSame(1, $DB::table('ingredient_prices')->where('supplier_invoice_id', $b)->count());
        $d = $this->ok($this->a->request('DELETE', "/api/supplier-invoices/{$b}"));
        $this->assertSame([1, 1], [$d['prices'], $d['archived']]);
        $this->assertNull($DB::table('supplier_invoices')->where('id', $b)->first());
        $this->assertNotNull($DB::table('ingredients')->where('id', $burrata)->value('archived_at'));
        $this->assertSame(0, $DB::table('ingredient_prices')->where('ingredient_id', $burrata)->count());
        // la fattura si può ricaricare
        $this->assertNotEmpty($this->ok($this->upload(['F/2.xml' => self::xmlLines('F/2', '2026-11-20', [['BF/2', 'STRACCIATELLA 250 GR', '4', 'NR', '1.50', 0]])]))['created']);
    }
}
