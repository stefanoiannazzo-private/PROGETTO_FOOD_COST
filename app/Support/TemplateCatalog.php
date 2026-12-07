<?php

declare(strict_types=1);

namespace App\Support;

/**
 * NUOVO (D50) — contenuto iniziale del catalogo di ricette modello: trattoria/ristorante e pizzeria.
 * Solo voci generiche (nessun prodotto, prezzo o fornitore), grammature consigliate, fasi con tempi, ruolo e strumento consigliati.
 *
 * Voce:  [nome, quantità, unità (g|ml|pz), categoria, facoltativa?, parole chiave/abbreviazioni extra]
 * Fase:  [nome, minuti, opzioni]  opzioni: role => [ruolo, minuti attivi], eq => [tipo di strumento, minuti], wait => true, desc => testo
 * Ruoli: cuoco, aiuto cuoco, pizzaiolo, pasticcere. Strumenti: fuochi, forno, forno pizza, friggitrice, planetaria, impastatrice, abbattitore, frigorifero.
 */
final class TemplateCatalog
{
    public static function all(): array
    {
        return [...self::ristorante(), ...self::pizzeria()];
    }

    private static function ristorante(): array
    {
        $r = 'ristorante';

        return [
            // ------------------------------------------------------------ antipasti
            ['bruschette-pomodoro', 'Bruschette al pomodoro', 'Antipasti', $r, 4, 'Pane tostato con pomodoro fresco, aglio, basilico e olio.', [
                ['Pane casereccio', 320, 'g', 'Panetteria', false, ['pagnotta', 'filone']],
                ['Pomodori ramati', 400, 'g', 'Verdure', false, ['pomodoro', 'pom.']],
                ['Aglio', 5, 'g', 'Verdure'],
                ['Basilico fresco', 8, 'g', 'Verdure', false, ['basil']],
                ['Olio extravergine di oliva', 30, 'ml', 'Condimenti', false, ['evo', 'olio e.v.o.']],
                ['Sale fino', 3, 'g', 'Spezie'],
            ], [
                ['Taglio e condimento del pomodoro', 8, ['role' => ['cuoco', 8]]],
                ['Tostatura del pane', 5, ['role' => ['cuoco', 2], 'eq' => ['forno', 5]]],
                ['Composizione', 3, ['role' => ['cuoco', 3]]],
            ]],
            ['tagliere-salumi-formaggi', 'Tagliere di salumi e formaggi', 'Antipasti', $r, 2, 'Selezione di salumi affettati e formaggi con miele e confettura.', [
                ['Prosciutto crudo', 60, 'g', 'Salumi', false, ['crudo', 'prosc.']],
                ['Salame', 50, 'g', 'Salumi', false, ['salam']],
                ['Mortadella', 50, 'g', 'Salumi', false, ['mortad']],
                ['Pecorino stagionato', 60, 'g', 'Latticini', false, ['pecor']],
                ['Formaggio molle (stracchino o crescenza)', 60, 'g', 'Latticini', true, ['stracchino', 'crescenza']],
                ['Miele', 15, 'g', 'Dolciario', true],
                ['Confettura', 20, 'g', 'Dolciario', true, ['marmellata']],
                ['Pane casereccio', 100, 'g', 'Panetteria', false, ['pagnotta', 'filone']],
            ], [
                ['Affettatura', 6, ['role' => ['aiuto cuoco', 6], 'eq' => ['affettatrice', 6]]],
                ['Composizione del tagliere', 4, ['role' => ['aiuto cuoco', 4]]],
            ]],
            ['vitello-tonnato', 'Vitello tonnato', 'Antipasti', $r, 6, 'Girello di vitello cotto in brodo aromatico, a fette sottili con salsa tonnata.', [
                ['Girello di vitello', 800, 'g', 'Carni', false, ['girello', 'magatello']],
                ['Cipolle', 100, 'g', 'Verdure'],
                ['Carote', 80, 'g', 'Verdure'],
                ['Sedano', 60, 'g', 'Verdure'],
                ['Vino bianco', 150, 'ml', 'Vini', false, ['vino bianco']],
                ['Tonno sott’olio', 160, 'g', 'Conserve', false, ['tonno']],
                ['Capperi', 20, 'g', 'Conserve', false, ['capperi']],
                ['Acciughe sott’olio', 15, 'g', 'Conserve', false, ['alici', 'acciughe']],
                ['Uova', 2, 'pz', 'Uova'],
                ['Olio di semi', 150, 'ml', 'Condimenti', false, ['semi di girasole', 'olio semi']],
                ['Sale fino', 8, 'g', 'Spezie'],
            ], [
                ['Cottura della carne in brodo', 70, ['role' => ['cuoco', 10], 'eq' => ['fuochi', 70]]],
                ['Raffreddamento', 120, ['wait' => true, 'eq' => ['frigorifero', 120]]],
                ['Salsa tonnata', 10, ['role' => ['cuoco', 10]]],
                ['Affettatura e impiattamento', 10, ['role' => ['cuoco', 10], 'eq' => ['affettatrice', 5]]],
            ]],
            ['caprese', 'Caprese', 'Antipasti', $r, 2, 'Mozzarella e pomodoro con basilico e olio extravergine.', [
                ['Mozzarella', 250, 'g', 'Latticini', false, ['mozz', 'fior di latte', 'bufala']],
                ['Pomodori', 250, 'g', 'Verdure', false, ['pomodoro', 'cuore di bue', 'ramati']],
                ['Basilico fresco', 5, 'g', 'Verdure', false, ['basil']],
                ['Olio extravergine di oliva', 20, 'ml', 'Condimenti', false, ['evo']],
                ['Sale fino', 2, 'g', 'Spezie'],
            ], [
                ['Taglio e composizione', 5, ['role' => ['aiuto cuoco', 5]]],
            ]],
            ['parmigiana-melanzane', 'Parmigiana di melanzane', 'Antipasti', $r, 8, 'Melanzane fritte a strati con sugo di pomodoro, mozzarella e parmigiano, gratinate in forno.', [
                ['Melanzane', 1500, 'g', 'Verdure', false, ['melanz']],
                ['Passata di pomodoro', 700, 'g', 'Conserve', false, ['passata', 'pomodoro']],
                ['Mozzarella', 400, 'g', 'Latticini', false, ['mozz', 'fior di latte']],
                ['Parmigiano grattugiato', 120, 'g', 'Latticini', false, ['parmigiano', 'grana', 'parm.']],
                ['Olio di semi per frittura', 500, 'ml', 'Condimenti', false, ['semi', 'arachide', 'girasole']],
                ['Farina 00', 80, 'g', 'Farine', true],
                ['Basilico fresco', 10, 'g', 'Verdure', false, ['basil']],
                ['Cipolle', 60, 'g', 'Verdure'],
                ['Sale fino', 10, 'g', 'Spezie'],
            ], [
                ['Taglio e spurgo delle melanzane', 40, ['role' => ['aiuto cuoco', 10], 'desc' => 'Fette con sale per 30 minuti, poi asciugate.']],
                ['Frittura', 25, ['role' => ['cuoco', 25], 'eq' => ['friggitrice', 25]]],
                ['Sugo di pomodoro', 25, ['role' => ['cuoco', 5], 'eq' => ['fuochi', 25]]],
                ['Composizione a strati', 10, ['role' => ['cuoco', 10]]],
                ['Cottura in forno', 35, ['eq' => ['forno', 35]]],
                ['Riposo', 30, ['wait' => true]],
            ]],
            ['frittura-calamari', 'Frittura di calamari', 'Antipasti', $r, 4, 'Anelli di calamaro infarinati e fritti, con limone.', [
                ['Calamari', 700, 'g', 'Pesce', false, ['calamaro', 'totani']],
                ['Farina di semola', 120, 'g', 'Farine', false, ['semola rimacinata', 'semola']],
                ['Olio di semi per frittura', 400, 'ml', 'Condimenti', false, ['semi', 'arachide', 'girasole']],
                ['Limoni', 100, 'g', 'Frutta', false, ['limone']],
                ['Sale fino', 5, 'g', 'Spezie'],
            ], [
                ['Pulizia e taglio dei calamari', 20, ['role' => ['aiuto cuoco', 20]]],
                ['Infarinatura e frittura', 8, ['role' => ['cuoco', 8], 'eq' => ['friggitrice', 8]]],
            ]],
            ['crostini-fegatini', 'Crostini toscani', 'Antipasti', $r, 6, 'Crostini con paté di fegatini di pollo, capperi e acciughe.', [
                ['Fegatini di pollo', 300, 'g', 'Carni', false, ['fegatini', 'fegato di pollo']],
                ['Cipolle', 80, 'g', 'Verdure'],
                ['Burro', 30, 'g', 'Latticini'],
                ['Vin Santo o vino bianco', 60, 'ml', 'Vini', false, ['vin santo', 'vino bianco']],
                ['Capperi', 15, 'g', 'Conserve'],
                ['Acciughe sott’olio', 10, 'g', 'Conserve', false, ['alici']],
                ['Pane toscano', 300, 'g', 'Panetteria', false, ['pane sciocco', 'pagnotta']],
                ['Brodo vegetale', 100, 'ml', 'Condimenti', true, ['brodo']],
            ], [
                ['Rosolatura e cottura dei fegatini', 25, ['role' => ['cuoco', 15], 'eq' => ['fuochi', 25]]],
                ['Tritatura e crostini', 10, ['role' => ['cuoco', 10], 'eq' => ['forno', 5]]],
            ]],

            // ------------------------------------------------------------ primi
            ['carbonara', 'Spaghetti alla carbonara', 'Primi', $r, 4, 'Guanciale croccante, crema di tuorli e pecorino, pepe nero.', [
                ['Spaghetti', 400, 'g', 'Pasta', false, ['spaghetti', 'spagh']],
                ['Guanciale', 150, 'g', 'Salumi', false, ['guanc', 'guanciale stag']],
                ['Pecorino romano', 80, 'g', 'Latticini', false, ['pecorino', 'pecor']],
                ['Tuorli d’uovo', 6, 'pz', 'Uova', false, ['uova', 'uovo']],
                ['Pepe nero', 2, 'g', 'Spezie', false, ['pepe']],
                ['Sale grosso (acqua di cottura)', 20, 'g', 'Spezie', true, ['sale grosso']],
            ], [
                ['Taglio e rosolatura del guanciale', 8, ['role' => ['cuoco', 8], 'eq' => ['fuochi', 8]]],
                ['Cottura della pasta', 10, ['role' => ['cuoco', 2], 'eq' => ['fuochi', 10]]],
                ['Crema di tuorli e mantecatura', 5, ['role' => ['cuoco', 5]]],
            ]],
            ['amatriciana', 'Bucatini all’amatriciana', 'Primi', $r, 4, 'Guanciale, pomodoro, pecorino romano e un tocco di peperoncino.', [
                ['Bucatini', 400, 'g', 'Pasta', false, ['bucatini', 'spaghetti']],
                ['Guanciale', 150, 'g', 'Salumi', false, ['guanc']],
                ['Pomodori pelati', 400, 'g', 'Conserve', false, ['pelati', 'pomodoro']],
                ['Pecorino romano', 60, 'g', 'Latticini', false, ['pecorino']],
                ['Vino bianco', 50, 'ml', 'Vini', true],
                ['Peperoncino', 1, 'g', 'Spezie', true],
            ], [
                ['Rosolatura del guanciale', 8, ['role' => ['cuoco', 5], 'eq' => ['fuochi', 8]]],
                ['Sugo', 15, ['role' => ['cuoco', 3], 'eq' => ['fuochi', 15]]],
                ['Cottura della pasta e mantecatura', 12, ['role' => ['cuoco', 4], 'eq' => ['fuochi', 12]]],
            ]],
            ['cacio-e-pepe', 'Tonnarelli cacio e pepe', 'Primi', $r, 4, 'Crema di pecorino romano e pepe nero tostato.', [
                ['Tonnarelli o spaghetti', 400, 'g', 'Pasta', false, ['tonnarelli', 'spaghetti']],
                ['Pecorino romano', 160, 'g', 'Latticini', false, ['pecorino']],
                ['Pepe nero in grani', 6, 'g', 'Spezie', false, ['pepe']],
            ], [
                ['Tostatura del pepe', 2, ['role' => ['cuoco', 2], 'eq' => ['fuochi', 2]]],
                ['Cottura della pasta', 10, ['role' => ['cuoco', 2], 'eq' => ['fuochi', 10]]],
                ['Mantecatura', 4, ['role' => ['cuoco', 4]]],
            ]],
            ['tagliatelle-ragu', 'Tagliatelle al ragù', 'Primi', $r, 6, 'Tagliatelle all’uovo con ragù di carne cotto a lungo.', [
                ['Tagliatelle all’uovo', 600, 'g', 'Pasta', false, ['tagliatelle', 'pasta all’uovo']],
                ['Carne macinata di manzo', 400, 'g', 'Carni', false, ['macinato', 'macinata']],
                ['Pancetta', 100, 'g', 'Salumi', true, ['pancetta']],
                ['Passata di pomodoro', 300, 'g', 'Conserve', false, ['passata']],
                ['Cipolle', 80, 'g', 'Verdure'],
                ['Carote', 60, 'g', 'Verdure'],
                ['Sedano', 50, 'g', 'Verdure'],
                ['Vino rosso', 100, 'ml', 'Vini', false, ['vino rosso']],
                ['Latte intero', 100, 'ml', 'Latticini', true, ['latte']],
                ['Olio extravergine di oliva', 30, 'ml', 'Condimenti', false, ['evo']],
                ['Parmigiano grattugiato', 60, 'g', 'Latticini', false, ['parmigiano', 'grana']],
            ], [
                ['Soffritto e rosolatura', 20, ['role' => ['cuoco', 15], 'eq' => ['fuochi', 20]]],
                ['Cottura lenta del ragù', 150, ['role' => ['cuoco', 10], 'eq' => ['fuochi', 150]]],
                ['Cottura della pasta e mantecatura', 6, ['role' => ['cuoco', 5], 'eq' => ['fuochi', 6]]],
            ]],
            ['lasagne-bolognese', 'Lasagne alla bolognese', 'Primi', $r, 8, 'Sfoglia all’uovo, ragù, besciamella e parmigiano.', [
                ['Sfoglia per lasagne', 500, 'g', 'Pasta', false, ['lasagne', 'sfoglia']],
                ['Carne macinata mista', 600, 'g', 'Carni', false, ['macinato', 'macinata']],
                ['Passata di pomodoro', 500, 'g', 'Conserve', false, ['passata']],
                ['Cipolle', 80, 'g', 'Verdure'],
                ['Carote', 60, 'g', 'Verdure'],
                ['Sedano', 50, 'g', 'Verdure'],
                ['Latte intero', 1000, 'ml', 'Latticini', false, ['latte']],
                ['Burro', 80, 'g', 'Latticini'],
                ['Farina 00', 80, 'g', 'Farine'],
                ['Parmigiano grattugiato', 150, 'g', 'Latticini', false, ['parmigiano', 'grana']],
                ['Noce moscata', 1, 'g', 'Spezie', true],
            ], [
                ['Ragù', 120, ['role' => ['cuoco', 20], 'eq' => ['fuochi', 120]]],
                ['Besciamella', 15, ['role' => ['cuoco', 15], 'eq' => ['fuochi', 15]]],
                ['Composizione a strati', 15, ['role' => ['cuoco', 15]]],
                ['Cottura in forno', 40, ['eq' => ['forno', 40]]],
                ['Riposo', 20, ['wait' => true]],
            ]],
            ['risotto-funghi', 'Risotto ai funghi porcini', 'Primi', $r, 4, 'Riso Carnaroli mantecato con porcini, burro e parmigiano.', [
                ['Riso Carnaroli', 320, 'g', 'Riso e cereali', false, ['carnaroli', 'riso', 'arborio']],
                ['Funghi porcini', 300, 'g', 'Verdure', false, ['porcini', 'funghi']],
                ['Cipolle', 50, 'g', 'Verdure'],
                ['Vino bianco', 80, 'ml', 'Vini'],
                ['Brodo vegetale', 1200, 'ml', 'Condimenti', false, ['brodo', 'dado']],
                ['Burro', 50, 'g', 'Latticini'],
                ['Parmigiano grattugiato', 60, 'g', 'Latticini', false, ['parmigiano', 'grana']],
                ['Prezzemolo fresco', 5, 'g', 'Verdure', true],
            ], [
                ['Pulizia e trifolatura dei funghi', 15, ['role' => ['cuoco', 15], 'eq' => ['fuochi', 8]]],
                ['Tostatura e cottura del riso', 18, ['role' => ['cuoco', 18], 'eq' => ['fuochi', 18]]],
                ['Mantecatura', 3, ['role' => ['cuoco', 3]]],
            ]],
            ['risotto-milanese', 'Risotto alla milanese', 'Primi', $r, 4, 'Riso allo zafferano mantecato con burro e parmigiano.', [
                ['Riso Carnaroli', 320, 'g', 'Riso e cereali', false, ['carnaroli', 'riso']],
                ['Zafferano', 0.3, 'g', 'Spezie', false, ['zafferano', 'pistilli']],
                ['Cipolle', 50, 'g', 'Verdure'],
                ['Vino bianco', 80, 'ml', 'Vini'],
                ['Brodo di carne', 1200, 'ml', 'Condimenti', false, ['brodo']],
                ['Burro', 60, 'g', 'Latticini'],
                ['Parmigiano grattugiato', 60, 'g', 'Latticini', false, ['parmigiano', 'grana']],
            ], [
                ['Tostatura e cottura del riso', 18, ['role' => ['cuoco', 18], 'eq' => ['fuochi', 18]]],
                ['Mantecatura', 3, ['role' => ['cuoco', 3]]],
            ]],
            ['spaghetti-vongole', 'Spaghetti alle vongole', 'Primi', $r, 4, 'Vongole aperte in padella con aglio, olio, prezzemolo e vino bianco.', [
                ['Spaghetti', 400, 'g', 'Pasta', false, ['spaghetti']],
                ['Vongole veraci', 1000, 'g', 'Pesce', false, ['vongole', 'lupini']],
                ['Aglio', 8, 'g', 'Verdure'],
                ['Olio extravergine di oliva', 50, 'ml', 'Condimenti', false, ['evo']],
                ['Prezzemolo fresco', 10, 'g', 'Verdure', false, ['prezzemolo']],
                ['Vino bianco', 60, 'ml', 'Vini', true],
                ['Peperoncino', 1, 'g', 'Spezie', true],
            ], [
                ['Spurgo delle vongole', 60, ['wait' => true, 'eq' => ['frigorifero', 60]]],
                ['Apertura delle vongole', 6, ['role' => ['cuoco', 6], 'eq' => ['fuochi', 6]]],
                ['Cottura della pasta e mantecatura', 10, ['role' => ['cuoco', 4], 'eq' => ['fuochi', 10]]],
            ]],
            ['pasta-pomodoro-basilico', 'Pasta al pomodoro e basilico', 'Primi', $r, 4, 'Sugo semplice di pomodoro con aglio, olio e basilico.', [
                ['Pasta corta o spaghetti', 400, 'g', 'Pasta', false, ['penne', 'spaghetti', 'rigatoni', 'paccheri']],
                ['Pomodori pelati', 600, 'g', 'Conserve', false, ['pelati', 'pomodoro', 'datterini']],
                ['Aglio', 5, 'g', 'Verdure'],
                ['Basilico fresco', 8, 'g', 'Verdure', false, ['basil']],
                ['Olio extravergine di oliva', 40, 'ml', 'Condimenti', false, ['evo']],
                ['Parmigiano grattugiato', 40, 'g', 'Latticini', true, ['parmigiano', 'grana']],
            ], [
                ['Sugo', 20, ['role' => ['cuoco', 4], 'eq' => ['fuochi', 20]]],
                ['Cottura della pasta e mantecatura', 11, ['role' => ['cuoco', 3], 'eq' => ['fuochi', 11]]],
            ]],
            ['gnocchi-sorrentina', 'Gnocchi alla sorrentina', 'Primi', $r, 4, 'Gnocchi di patate con pomodoro, mozzarella e basilico, gratinati.', [
                ['Patate', 1000, 'g', 'Verdure', false, ['patate']],
                ['Farina 00', 250, 'g', 'Farine'],
                ['Uova', 1, 'pz', 'Uova'],
                ['Passata di pomodoro', 400, 'g', 'Conserve', false, ['passata']],
                ['Mozzarella', 200, 'g', 'Latticini', false, ['mozz', 'fior di latte']],
                ['Parmigiano grattugiato', 40, 'g', 'Latticini', false, ['parmigiano', 'grana']],
                ['Basilico fresco', 8, 'g', 'Verdure'],
            ], [
                ['Lessatura delle patate', 35, ['role' => ['aiuto cuoco', 5], 'eq' => ['fuochi', 35]]],
                ['Impasto e taglio degli gnocchi', 25, ['role' => ['cuoco', 25]]],
                ['Sugo e cottura degli gnocchi', 15, ['role' => ['cuoco', 5], 'eq' => ['fuochi', 15]]],
                ['Gratinatura', 8, ['eq' => ['forno', 8]]],
            ]],
            ['pasta-e-fagioli', 'Pasta e fagioli', 'Primi', $r, 6, 'Minestra densa di fagioli borlotti con pasta mista e rosmarino.', [
                ['Fagioli borlotti secchi', 300, 'g', 'Legumi', false, ['borlotti', 'fagioli']],
                ['Pasta mista', 240, 'g', 'Pasta', false, ['ditalini', 'pasta mista']],
                ['Cipolle', 80, 'g', 'Verdure'],
                ['Carote', 60, 'g', 'Verdure'],
                ['Sedano', 50, 'g', 'Verdure'],
                ['Pomodori pelati', 150, 'g', 'Conserve', true, ['pelati', 'passata']],
                ['Rosmarino fresco', 3, 'g', 'Verdure', true],
                ['Olio extravergine di oliva', 50, 'ml', 'Condimenti', false, ['evo']],
            ], [
                ['Ammollo dei fagioli', 720, ['wait' => true, 'desc' => 'Una notte in acqua fredda.']],
                ['Cottura dei fagioli', 90, ['role' => ['cuoco', 10], 'eq' => ['fuochi', 90]]],
                ['Soffritto e cottura della pasta', 20, ['role' => ['cuoco', 8], 'eq' => ['fuochi', 20]]],
            ]],
            ['orecchiette-cime-rapa', 'Orecchiette con cime di rapa', 'Primi', $r, 4, 'Orecchiette cotte con le cime di rapa, aglio, acciughe e peperoncino.', [
                ['Orecchiette', 400, 'g', 'Pasta', false, ['orecchiette']],
                ['Cime di rapa', 1000, 'g', 'Verdure', false, ['cime di rapa', 'broccoletti', 'friarielli']],
                ['Aglio', 6, 'g', 'Verdure'],
                ['Acciughe sott’olio', 20, 'g', 'Conserve', true, ['alici']],
                ['Olio extravergine di oliva', 60, 'ml', 'Condimenti', false, ['evo']],
                ['Peperoncino', 1, 'g', 'Spezie', true],
                ['Pangrattato', 30, 'g', 'Panetteria', true, ['pan grattato']],
            ], [
                ['Pulizia delle cime', 15, ['role' => ['aiuto cuoco', 15]]],
                ['Cottura di pasta e cime', 14, ['role' => ['cuoco', 3], 'eq' => ['fuochi', 14]]],
                ['Saltatura in padella', 4, ['role' => ['cuoco', 4], 'eq' => ['fuochi', 4]]],
            ]],

            // ------------------------------------------------------------ secondi
            ['scaloppine-limone', 'Scaloppine al limone', 'Secondi', $r, 4, 'Fettine di vitello infarinate, cotte in padella e sfumate al limone.', [
                ['Fettine di vitello', 500, 'g', 'Carni', false, ['fesa', 'fettine', 'scaloppine']],
                ['Farina 00', 40, 'g', 'Farine'],
                ['Burro', 40, 'g', 'Latticini'],
                ['Limoni', 120, 'g', 'Frutta', false, ['limone']],
                ['Prezzemolo fresco', 5, 'g', 'Verdure', true],
            ], [
                ['Battitura e infarinatura', 8, ['role' => ['cuoco', 8]]],
                ['Cottura in padella', 6, ['role' => ['cuoco', 6], 'eq' => ['fuochi', 6]]],
            ]],
            ['saltimbocca', 'Saltimbocca alla romana', 'Secondi', $r, 4, 'Fettine di vitello con prosciutto crudo e salvia, sfumate al vino bianco.', [
                ['Fettine di vitello', 500, 'g', 'Carni', false, ['fesa', 'fettine']],
                ['Prosciutto crudo', 100, 'g', 'Salumi', false, ['crudo']],
                ['Salvia fresca', 5, 'g', 'Verdure', false, ['salvia']],
                ['Burro', 40, 'g', 'Latticini'],
                ['Vino bianco', 80, 'ml', 'Vini'],
                ['Farina 00', 20, 'g', 'Farine', true],
            ], [
                ['Preparazione dei saltimbocca', 10, ['role' => ['cuoco', 10]]],
                ['Cottura in padella', 6, ['role' => ['cuoco', 6], 'eq' => ['fuochi', 6]]],
            ]],
            ['cotoletta-milanese', 'Cotoletta alla milanese', 'Secondi', $r, 4, 'Costoletta di vitello impanata e fritta nel burro chiarificato.', [
                ['Costolette di vitello', 1000, 'g', 'Carni', false, ['costoletta', 'carré', 'lombata']],
                ['Uova', 3, 'pz', 'Uova'],
                ['Pangrattato', 150, 'g', 'Panetteria', false, ['pan grattato']],
                ['Burro chiarificato', 200, 'g', 'Latticini', false, ['burro']],
                ['Limoni', 100, 'g', 'Frutta', true],
            ], [
                ['Battitura e impanatura', 12, ['role' => ['cuoco', 12]]],
                ['Frittura nel burro', 10, ['role' => ['cuoco', 10], 'eq' => ['fuochi', 10]]],
            ]],
            ['tagliata-manzo', 'Tagliata di manzo con rucola e grana', 'Secondi', $r, 4, 'Controfiletto alla piastra, a fette, con rucola e scaglie di grana.', [
                ['Controfiletto di manzo', 900, 'g', 'Carni', false, ['controfiletto', 'roastbeef', 'lombata', 'entrecote']],
                ['Rucola', 80, 'g', 'Verdure', false, ['rucola']],
                ['Grana a scaglie', 60, 'g', 'Latticini', false, ['grana', 'parmigiano']],
                ['Olio extravergine di oliva', 30, 'ml', 'Condimenti', false, ['evo']],
                ['Sale grosso', 6, 'g', 'Spezie', false, ['sale']],
                ['Rosmarino fresco', 3, 'g', 'Verdure', true],
            ], [
                ['Cottura alla piastra', 10, ['role' => ['cuoco', 10], 'eq' => ['piastra', 10]]],
                ['Riposo della carne', 5, ['wait' => true]],
                ['Taglio e impiattamento', 5, ['role' => ['cuoco', 5]]],
            ]],
            ['brasato-barolo', 'Brasato al vino rosso', 'Secondi', $r, 8, 'Manzo marinato e cotto lentamente nel vino rosso con le verdure.', [
                ['Cappello del prete di manzo', 1500, 'g', 'Carni', false, ['cappello del prete', 'reale', 'girello']],
                ['Vino rosso', 750, 'ml', 'Vini', false, ['barolo', 'nebbiolo', 'vino rosso']],
                ['Cipolle', 150, 'g', 'Verdure'],
                ['Carote', 120, 'g', 'Verdure'],
                ['Sedano', 80, 'g', 'Verdure'],
                ['Aglio', 6, 'g', 'Verdure'],
                ['Rosmarino fresco', 4, 'g', 'Verdure', true],
                ['Burro', 40, 'g', 'Latticini'],
            ], [
                ['Marinatura', 720, ['wait' => true, 'eq' => ['frigorifero', 720]]],
                ['Rosolatura', 15, ['role' => ['cuoco', 15], 'eq' => ['fuochi', 15]]],
                ['Brasatura', 180, ['role' => ['cuoco', 10], 'eq' => ['fuochi', 180]]],
                ['Salsa e taglio', 15, ['role' => ['cuoco', 15]]],
            ]],
            ['pollo-cacciatora', 'Pollo alla cacciatora', 'Secondi', $r, 4, 'Pollo a pezzi in umido con pomodoro, olive, rosmarino e vino.', [
                ['Pollo a pezzi', 1200, 'g', 'Carni', false, ['pollo', 'sovracosce', 'cosce']],
                ['Pomodori pelati', 400, 'g', 'Conserve', false, ['pelati']],
                ['Olive nere', 60, 'g', 'Conserve', true, ['olive', 'taggiasche']],
                ['Cipolle', 100, 'g', 'Verdure'],
                ['Vino rosso', 120, 'ml', 'Vini'],
                ['Rosmarino fresco', 3, 'g', 'Verdure'],
                ['Olio extravergine di oliva', 40, 'ml', 'Condimenti', false, ['evo']],
            ], [
                ['Rosolatura del pollo', 15, ['role' => ['cuoco', 12], 'eq' => ['fuochi', 15]]],
                ['Cottura in umido', 45, ['role' => ['cuoco', 5], 'eq' => ['fuochi', 45]]],
            ]],
            ['branzino-forno', 'Branzino al forno con patate', 'Secondi', $r, 4, 'Branzino intero al forno su letto di patate, con olive e pomodorini.', [
                ['Branzino', 1600, 'g', 'Pesce', false, ['spigola', 'branzino', 'orata']],
                ['Patate', 800, 'g', 'Verdure'],
                ['Pomodorini', 200, 'g', 'Verdure', true, ['datterini', 'ciliegini']],
                ['Olive nere', 50, 'g', 'Conserve', true, ['olive']],
                ['Olio extravergine di oliva', 60, 'ml', 'Condimenti', false, ['evo']],
                ['Limoni', 100, 'g', 'Frutta', true],
                ['Prezzemolo fresco', 5, 'g', 'Verdure', true],
            ], [
                ['Pulizia del pesce e taglio delle patate', 20, ['role' => ['cuoco', 20]]],
                ['Cottura in forno', 35, ['role' => ['cuoco', 3], 'eq' => ['forno', 35]]],
                ['Sfilettatura e impiattamento', 8, ['role' => ['cuoco', 8]]],
            ]],
            ['filetto-pepe-verde', 'Filetto al pepe verde', 'Secondi', $r, 4, 'Medaglioni di filetto in padella con salsa al pepe verde e panna.', [
                ['Filetto di manzo', 720, 'g', 'Carni', false, ['filetto di manzo', 'filetto bovino', 'filetto di scottona', 'filetto di vitellone']],
                ['Pepe verde in salamoia', 20, 'g', 'Spezie', false, ['pepe verde']],
                ['Panna fresca', 150, 'ml', 'Latticini', false, ['panna']],
                ['Brandy', 40, 'ml', 'Liquori', true, ['cognac', 'brandy']],
                ['Burro', 30, 'g', 'Latticini'],
            ], [
                ['Cottura del filetto', 8, ['role' => ['cuoco', 8], 'eq' => ['fuochi', 8]]],
                ['Salsa al pepe verde', 5, ['role' => ['cuoco', 5], 'eq' => ['fuochi', 5]]],
            ]],
            ['polpette-sugo', 'Polpette al sugo', 'Secondi', $r, 6, 'Polpette di carne e pane cotte nel sugo di pomodoro.', [
                ['Carne macinata mista', 600, 'g', 'Carni', false, ['macinato', 'macinata']],
                ['Pane raffermo', 100, 'g', 'Panetteria', false, ['pane']],
                ['Latte intero', 100, 'ml', 'Latticini', false, ['latte']],
                ['Uova', 2, 'pz', 'Uova'],
                ['Parmigiano grattugiato', 60, 'g', 'Latticini', false, ['parmigiano', 'grana']],
                ['Passata di pomodoro', 700, 'g', 'Conserve', false, ['passata']],
                ['Prezzemolo fresco', 5, 'g', 'Verdure', true],
            ], [
                ['Impasto e formatura', 25, ['role' => ['cuoco', 25]]],
                ['Cottura nel sugo', 40, ['role' => ['cuoco', 5], 'eq' => ['fuochi', 40]]],
            ]],
            ['baccala-vicentina', 'Baccalà in umido con pomodoro e olive', 'Secondi', $r, 4, 'Baccalà ammollato, cotto in umido con pomodoro, olive e capperi.', [
                ['Baccalà ammollato', 800, 'g', 'Pesce', false, ['baccalà', 'merluzzo']],
                ['Pomodori pelati', 400, 'g', 'Conserve', false, ['pelati']],
                ['Olive nere', 60, 'g', 'Conserve', false, ['olive']],
                ['Capperi', 15, 'g', 'Conserve', true],
                ['Cipolle', 80, 'g', 'Verdure'],
                ['Olio extravergine di oliva', 50, 'ml', 'Condimenti', false, ['evo']],
            ], [
                ['Taglio del baccalà', 10, ['role' => ['cuoco', 10]]],
                ['Cottura in umido', 30, ['role' => ['cuoco', 5], 'eq' => ['fuochi', 30]]],
            ]],

            // ------------------------------------------------------------ contorni
            ['patate-forno', 'Patate al forno con rosmarino', 'Contorni', $r, 4, 'Patate a spicchi arrostite con aglio, rosmarino e olio.', [
                ['Patate', 1000, 'g', 'Verdure', false, ['patate']],
                ['Olio extravergine di oliva', 50, 'ml', 'Condimenti', false, ['evo']],
                ['Rosmarino fresco', 4, 'g', 'Verdure'],
                ['Aglio', 6, 'g', 'Verdure', true],
                ['Sale fino', 8, 'g', 'Spezie'],
            ], [
                ['Pelatura e taglio', 15, ['role' => ['aiuto cuoco', 15]]],
                ['Cottura in forno', 45, ['role' => ['cuoco', 3], 'eq' => ['forno', 45]]],
            ]],
            ['verdure-grigliate', 'Verdure grigliate', 'Contorni', $r, 4, 'Zucchine, melanzane e peperoni alla griglia con olio ed erbe.', [
                ['Zucchine', 400, 'g', 'Verdure', false, ['zucchine']],
                ['Melanzane', 400, 'g', 'Verdure', false, ['melanzane']],
                ['Peperoni', 400, 'g', 'Verdure', false, ['peperoni']],
                ['Olio extravergine di oliva', 50, 'ml', 'Condimenti', false, ['evo']],
                ['Aglio', 4, 'g', 'Verdure', true],
                ['Prezzemolo fresco', 5, 'g', 'Verdure', true],
            ], [
                ['Taglio delle verdure', 15, ['role' => ['aiuto cuoco', 15]]],
                ['Grigliatura', 20, ['role' => ['cuoco', 20], 'eq' => ['piastra', 20]]],
                ['Condimento', 3, ['role' => ['cuoco', 3]]],
            ]],
            ['insalata-mista', 'Insalata mista', 'Contorni', $r, 4, 'Insalata, pomodori, carote e finocchi con olio e aceto.', [
                ['Insalata', 250, 'g', 'Verdure', false, ['lattuga', 'gentile', 'iceberg', 'misticanza']],
                ['Pomodori', 200, 'g', 'Verdure'],
                ['Carote', 100, 'g', 'Verdure'],
                ['Finocchi', 150, 'g', 'Verdure', true],
                ['Olio extravergine di oliva', 40, 'ml', 'Condimenti', false, ['evo']],
                ['Aceto di vino', 15, 'ml', 'Condimenti', false, ['aceto']],
            ], [
                ['Lavaggio e taglio', 12, ['role' => ['aiuto cuoco', 12]]],
            ]],

            // ------------------------------------------------------------ dessert
            ['tiramisu', 'Tiramisù', 'Dessert', $r, 8, 'Savoiardi al caffè, crema al mascarpone e cacao amaro.', [
                ['Mascarpone', 500, 'g', 'Latticini', false, ['mascarpone']],
                ['Uova', 5, 'pz', 'Uova'],
                ['Zucchero semolato', 120, 'g', 'Dolciario', false, ['zucchero']],
                ['Savoiardi', 300, 'g', 'Dolciario', false, ['savoiardi']],
                ['Caffè espresso', 300, 'ml', 'Caffetteria', false, ['caffè']],
                ['Cacao amaro in polvere', 20, 'g', 'Dolciario', false, ['cacao']],
            ], [
                ['Caffè e crema al mascarpone', 20, ['role' => ['pasticcere', 20], 'eq' => ['planetaria', 10]]],
                ['Composizione', 15, ['role' => ['pasticcere', 15]]],
                ['Riposo in frigorifero', 360, ['wait' => true, 'eq' => ['frigorifero', 360]]],
            ]],
            ['panna-cotta', 'Panna cotta ai frutti di bosco', 'Dessert', $r, 8, 'Panna cotta alla vaniglia con salsa di frutti di bosco.', [
                ['Panna fresca', 750, 'ml', 'Latticini', false, ['panna']],
                ['Latte intero', 250, 'ml', 'Latticini', false, ['latte']],
                ['Zucchero semolato', 120, 'g', 'Dolciario', false, ['zucchero']],
                ['Colla di pesce', 12, 'g', 'Dolciario', false, ['gelatina', 'colla di pesce']],
                ['Baccello di vaniglia', 1, 'pz', 'Dolciario', true, ['vaniglia']],
                ['Frutti di bosco', 300, 'g', 'Frutta', false, ['frutti di bosco', 'mirtilli', 'lamponi']],
            ], [
                ['Cottura della panna', 10, ['role' => ['pasticcere', 10], 'eq' => ['fuochi', 10]]],
                ['Riposo in frigorifero', 240, ['wait' => true, 'eq' => ['frigorifero', 240]]],
                ['Salsa di frutti di bosco', 10, ['role' => ['pasticcere', 5], 'eq' => ['fuochi', 10]]],
            ]],
            ['torta-cioccolato', 'Tortino al cioccolato dal cuore morbido', 'Dessert', $r, 6, 'Tortino caldo di cioccolato fondente con il cuore fuso.', [
                ['Cioccolato fondente', 200, 'g', 'Dolciario', false, ['fondente', 'cioccolato', 'cioc.']],
                ['Burro', 150, 'g', 'Latticini'],
                ['Uova', 4, 'pz', 'Uova'],
                ['Zucchero semolato', 100, 'g', 'Dolciario', false, ['zucchero']],
                ['Farina 00', 40, 'g', 'Farine'],
                ['Zucchero a velo', 10, 'g', 'Dolciario', true],
            ], [
                ['Impasto', 15, ['role' => ['pasticcere', 15], 'eq' => ['fuochi', 5]]],
                ['Riposo in frigorifero', 60, ['wait' => true, 'eq' => ['frigorifero', 60]]],
                ['Cottura', 12, ['eq' => ['forno', 12]]],
            ]],
            ['cantucci-vinsanto', 'Cantucci e Vin Santo', 'Dessert', $r, 4, 'Biscotti alle mandorle serviti con un bicchierino di Vin Santo.', [
                ['Cantucci alle mandorle', 160, 'g', 'Dolciario', false, ['cantucci', 'cantuccini']],
                ['Vin Santo', 240, 'ml', 'Vini', false, ['vin santo', 'vino da dessert']],
            ], [
                ['Servizio', 2, ['role' => ['aiuto cuoco', 2]]],
            ]],
        ];
    }

    private static function pizzeria(): array
    {
        $p = 'pizzeria';
        // impasto per una pizza da 250 g di panetto (idratazione 65%)
        $dough = [
            ['Farina per pizza', 150, 'g', 'Farine', false, ['farina 00', 'farina 0', 'farina pizza', 'caputo', 'manitoba']],
            ['Acqua', 98, 'ml', 'Bevande', true, ['acqua']],
            ['Sale fino', 4, 'g', 'Spezie'],
            ['Lievito di birra', 0.3, 'g', 'Farine', false, ['lievito']],
        ];
        $pizzaPhases = fn (int $topping, array $extra = []) => [
            ['Stesura del panetto', 2, ['role' => ['pizzaiolo', 2]]],
            ['Farcitura', $topping, ['role' => ['pizzaiolo', $topping]]],
            ['Cottura', 2, ['eq' => ['forno pizza', 2], 'role' => ['pizzaiolo', 1]]],
            ...$extra,
        ];
        $mozz = ['Fior di latte', 100, 'g', 'Latticini', false, ['fior di latte', 'mozz', 'mozzarella', 'fdl']];
        $pom = ['Pomodoro pelato per pizza', 80, 'g', 'Conserve', false, ['pelati', 'polpa', 'passata', 'pomodoro']];
        $evo = ['Olio extravergine di oliva', 8, 'ml', 'Condimenti', false, ['evo']];

        return [
            ['impasto-pizza', 'Impasto per pizza (12 panetti)', 'Impasti', $p, 12, 'Impasto a lunga lievitazione, panetti da 250 g.', [
                ['Farina per pizza', 1800, 'g', 'Farine', false, ['farina 00', 'farina 0', 'farina pizza', 'caputo']],
                ['Acqua', 1170, 'ml', 'Bevande', true, ['acqua']],
                ['Sale fino', 50, 'g', 'Spezie'],
                ['Lievito di birra', 3.5, 'g', 'Farine', false, ['lievito']],
            ], [
                ['Impasto', 20, ['role' => ['pizzaiolo', 8], 'eq' => ['impastatrice', 18]]],
                ['Puntata', 120, ['wait' => true]],
                ['Staglio dei panetti', 15, ['role' => ['pizzaiolo', 15]]],
                ['Maturazione in frigorifero', 1440, ['wait' => true, 'eq' => ['frigorifero', 1440]]],
                ['Acclimatamento', 180, ['wait' => true]],
            ]],
            ['pizza-margherita', 'Pizza margherita', 'Pizze', $p, 1, 'Pomodoro, fior di latte, basilico e olio extravergine.', [
                ...$dough, $pom, $mozz,
                ['Basilico fresco', 2, 'g', 'Verdure', false, ['basil']], $evo,
            ], $pizzaPhases(1)],
            ['pizza-marinara', 'Pizza marinara', 'Pizze', $p, 1, 'Pomodoro, aglio, origano e olio extravergine.', [
                ...$dough, ['Pomodoro pelato per pizza', 100, 'g', 'Conserve', false, ['pelati', 'polpa', 'passata', 'pomodoro']],
                ['Aglio', 3, 'g', 'Verdure'],
                ['Origano', 1, 'g', 'Spezie', false, ['origano']], $evo,
            ], $pizzaPhases(1)],
            ['pizza-diavola', 'Pizza diavola', 'Pizze', $p, 1, 'Pomodoro, fior di latte e salame piccante.', [
                ...$dough, $pom, $mozz,
                ['Salame piccante', 50, 'g', 'Salumi', false, ['spianata', 'salamino', 'ventricina', 'salame']], $evo,
            ], $pizzaPhases(1)],
            ['pizza-capricciosa', 'Pizza capricciosa', 'Pizze', $p, 1, 'Pomodoro, fior di latte, prosciutto cotto, funghi, carciofini e olive.', [
                ...$dough, $pom, $mozz,
                ['Prosciutto cotto', 40, 'g', 'Salumi', false, ['cotto']],
                ['Funghi champignon', 40, 'g', 'Verdure', false, ['champignon', 'funghi trifolati', 'prataioli']],
                ['Carciofini sott’olio', 30, 'g', 'Conserve', false, ['carciofi', 'carciofini']],
                ['Olive nere', 15, 'g', 'Conserve', true, ['olive']], $evo,
            ], $pizzaPhases(2)],
            ['pizza-quattro-formaggi', 'Pizza quattro formaggi', 'Pizze', $p, 1, 'Fior di latte, gorgonzola, fontina e parmigiano.', [
                ...$dough, $mozz,
                ['Gorgonzola', 30, 'g', 'Latticini', false, ['gorgonzola', 'gorg']],
                ['Fontina o formaggio fondente', 30, 'g', 'Latticini', false, ['fontina', 'emmental', 'provola']],
                ['Parmigiano grattugiato', 10, 'g', 'Latticini', false, ['parmigiano', 'grana']], $evo,
            ], $pizzaPhases(1)],
            ['pizza-prosciutto-funghi', 'Pizza prosciutto e funghi', 'Pizze', $p, 1, 'Pomodoro, fior di latte, prosciutto cotto e funghi.', [
                ...$dough, $pom, $mozz,
                ['Prosciutto cotto', 50, 'g', 'Salumi', false, ['cotto']],
                ['Funghi champignon', 50, 'g', 'Verdure', false, ['champignon', 'funghi trifolati', 'prataioli']], $evo,
            ], $pizzaPhases(1)],
            ['pizza-bufala', 'Pizza con mozzarella di bufala', 'Pizze', $p, 1, 'Pomodoro, mozzarella di bufala aggiunta all’uscita, basilico.', [
                ...$dough, $pom,
                ['Mozzarella di bufala', 100, 'g', 'Latticini', false, ['bufala']],
                ['Basilico fresco', 2, 'g', 'Verdure'], $evo,
            ], $pizzaPhases(1)],
            ['pizza-crudo-rucola', 'Pizza crudo, rucola e grana', 'Pizze', $p, 1, 'Pomodoro e fior di latte; all’uscita prosciutto crudo, rucola e scaglie di grana.', [
                ...$dough, $pom, $mozz,
                ['Prosciutto crudo', 40, 'g', 'Salumi', false, ['crudo']],
                ['Rucola', 15, 'g', 'Verdure'],
                ['Grana a scaglie', 15, 'g', 'Latticini', false, ['grana', 'parmigiano']], $evo,
            ], $pizzaPhases(2)],
            ['pizza-wurstel-patatine', 'Pizza würstel e patatine', 'Pizze', $p, 1, 'Pomodoro, fior di latte, würstel e patatine fritte.', [
                ...$dough, $pom, $mozz,
                ['Würstel', 50, 'g', 'Salumi', false, ['wurstel', 'würstel']],
                ['Patatine surgelate', 70, 'g', 'Surgelati', false, ['patatine', 'patate fritte']],
                ['Olio di semi per frittura', 30, 'ml', 'Condimenti', false, ['semi', 'girasole', 'arachide']],
            ], $pizzaPhases(1, [['Frittura delle patatine', 4, ['eq' => ['friggitrice', 4]]]])],
            ['pizza-ortolana', 'Pizza ortolana', 'Pizze', $p, 1, 'Fior di latte con verdure grigliate.', [
                ...$dough, $pom, $mozz,
                ['Zucchine', 40, 'g', 'Verdure'],
                ['Melanzane', 40, 'g', 'Verdure'],
                ['Peperoni', 40, 'g', 'Verdure'], $evo,
            ], $pizzaPhases(1, [['Grigliatura delle verdure', 6, ['role' => ['pizzaiolo', 3], 'eq' => ['piastra', 6]]]])],
            ['pizza-tonno-cipolla', 'Pizza tonno e cipolla', 'Pizze', $p, 1, 'Pomodoro, fior di latte, tonno e cipolla rossa.', [
                ...$dough, $pom, $mozz,
                ['Tonno sott’olio', 50, 'g', 'Conserve', false, ['tonno']],
                ['Cipolla rossa', 25, 'g', 'Verdure', false, ['cipolla', 'tropea']],
            ], $pizzaPhases(1)],
            ['pizza-salsiccia-friarielli', 'Pizza salsiccia e friarielli', 'Pizze', $p, 1, 'Fior di latte, salsiccia e friarielli ripassati.', [
                ...$dough, $mozz,
                ['Salsiccia', 60, 'g', 'Carni', false, ['salsiccia', 'luganega']],
                ['Friarielli', 60, 'g', 'Verdure', false, ['friarielli', 'cime di rapa', 'broccoletti']], $evo,
            ], $pizzaPhases(2)],
            ['calzone', 'Calzone al forno', 'Pizze', $p, 1, 'Ripieno di ricotta, fior di latte, prosciutto cotto e pomodoro.', [
                ...$dough, ['Pomodoro pelato per pizza', 40, 'g', 'Conserve', false, ['pelati', 'polpa', 'passata', 'pomodoro']], $mozz,
                ['Ricotta', 80, 'g', 'Latticini', false, ['ricotta']],
                ['Prosciutto cotto', 50, 'g', 'Salumi', false, ['cotto']], $evo,
            ], $pizzaPhases(2)],
            ['focaccia-rosmarino', 'Focaccia rosmarino e sale grosso', 'Pizze', $p, 1, 'Panetto steso, olio, rosmarino e sale grosso.', [
                ...$dough,
                ['Olio extravergine di oliva', 15, 'ml', 'Condimenti', false, ['evo']],
                ['Rosmarino fresco', 2, 'g', 'Verdure'],
                ['Sale grosso', 3, 'g', 'Spezie'],
            ], $pizzaPhases(1)],
        ];
    }
}
