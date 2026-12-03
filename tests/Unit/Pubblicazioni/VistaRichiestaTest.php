<?php

declare(strict_types=1);

namespace Tests\Unit\Pubblicazioni;

use App\Pubblicazioni\ConfigurazioneCampi;
use App\Pubblicazioni\RiepilogoRichiesta;
use App\Pubblicazioni\VistaRichiesta;
use PHPUnit\Framework\TestCase;

/** «Copia» su ogni campo della scheda del pannello: quali righe di VistaRichiesta hanno qualcosa da copiare e che cosa. */
final class VistaRichiestaTest extends TestCase
{
    /** @return array<string, mixed> */
    private function richiesta(array $cambi = []): array
    {
        return array_merge([
            'id' => 7, 'richiedente' => 'Rossi Maria', 'data_evento' => '2026-12-05', 'modalita' => 'online', 'url_docente' => "https://a.it/x?a=1&b=2 https://a.it/y",
            'altri_link_docente' => "https://b.it/1\r\nhttps://c.it/2", 'titolo' => ' Notte "dei" ricercatori <2026> ', 'sottotitolo' => 'Laboratori aperti',
            'contenuto' => "<p>Il <strong>programma</strong> &amp; gli orari.</p>\n<p>Per <em>tutti</em><br>fino a sera</p>\n<ul>\n<li>uno</li>\n<li>due</li>\n</ul>",
            'descrizione' => '<p>Una <b>serata</b>.</p>', 'per_cittadinanza' => 1, 'per_studenti' => 0, 'per_docenti' => 1, 'per_pta' => 0,
            'tag' => 'DIBEST, notizie', 'data_inizio_pubblicazione' => '2026-11-30', 'note' => "Prima riga\r\nSeconda riga",
        ], $cambi);
    }

    /** @return array<string, array{testo: string, html: ?string}|null> etichetta => quello che si copia (null: nessun pulsante) */
    private function copie(array $p, array $allegati = [], ?ConfigurazioneCampi $config = null): array
    {
        $out = [];
        foreach (VistaRichiesta::righe($p, $allegati, '../', $config) as $r) {
            $out[$r[0]] = $r[2] ?? null;
        }

        return $out;
    }

    public function testOgniCampoCompilatoHaIlSuoTestoDaCopiare(): void
    {
        $c = $this->copie($this->richiesta());
        $testi = array_map(static fn (?array $x): ?string => $x['testo'] ?? null, $c);
        $this->assertSame('Rossi Maria', $testi['Richiedente']);
        $this->assertSame('05/12/2026', $testi['Data dell\'evento']);
        $this->assertSame('30/11/2026', $testi['Data inizio pubblicazione']);
        $this->assertSame('Online', $testi['Modalità di svolgimento']);
        $this->assertSame('Cittadinanza, Docenti', $testi['Evento rivolto a']);
        $this->assertSame("https://a.it/x?a=1&b=2\nhttps://a.it/y", $testi['URL'], 'indirizzi così come sono, uno per riga');
        $this->assertSame("https://b.it/1\nhttps://c.it/2", $testi['URL/Link ad altre pagine']);
        $this->assertSame('Notte "dei" ricercatori <2026>', $testi['Titolo'], 'il testo com\'è: l\'escape per l\'attributo lo fa la pagina');
        $this->assertSame('DIBEST, notizie', $testi['Tag']);
        $this->assertSame("Prima riga\nSeconda riga", $testi['Note']);
        foreach (['Richiedente', 'Titolo', 'Note', 'URL', 'Data dell\'evento'] as $et) {
            $this->assertNull($c[$et]['html'], "$et si copia solo come testo");
        }
    }

    public function testIlContenutoELaVecchiaDescrizioneSiCopianoFormattati(): void
    {
        $c = $this->copie($this->richiesta());
        $this->assertSame("Il programma & gli orari.\n\nPer tutti\nfino a sera\n\nuno\ndue", $c['Contenuto']['testo']);
        $this->assertStringContainsString('<strong>programma</strong>', (string) $c['Contenuto']['html']);
        $this->assertStringContainsString('<em>tutti</em>', (string) $c['Contenuto']['html']);
        $this->assertSame('Una serata.', $c['Breve descrizione']['testo']);
        $this->assertSame('<p>Una <b>serata</b>.</p>', $c['Breve descrizione']['html']);
        // l'HTML da copiare è quello ripulito: niente script né attributi
        $c = $this->copie($this->richiesta(['descrizione' => '<p onclick="x()">Testo<script>alert(1)</script></p>']));
        $this->assertSame('<p>Testo</p>', $c['Breve descrizione']['html']);
        // riga scritta a mano, senza tag: solo testo, con i suoi a capo
        $c = $this->copie($this->richiesta(['descrizione' => "Prima riga\r\nSeconda & ultima"]));
        $this->assertSame(['testo' => "Prima riga\nSeconda & ultima", 'html' => null], $c['Breve descrizione']);
    }

    /** La «Breve descrizione» non si chiede più: la scheda (e l'email) la mostrano solo alle richieste di prima che ce l'hanno, dopo il contenuto. */
    public function testLaVecchiaDescrizioneCompareSoloSeLaRichiestaCeLHa(): void
    {
        $etichette = static fn (array $righe): array => array_column($righe, 0);
        $con = $etichette(VistaRichiesta::righe($this->richiesta(), []));
        $this->assertSame((int) array_search('Contenuto', $con, true) + 1, array_search('Breve descrizione', $con, true));
        foreach ([null, '', '   ', '<p>&nbsp;</p>'] as $vuota) {
            $this->assertNotContains('Breve descrizione', $etichette(VistaRichiesta::righe($this->richiesta(['descrizione' => $vuota]), [])), var_export($vuota, true));
            $this->assertNotContains('Breve descrizione', $etichette(RiepilogoRichiesta::righe($this->richiesta(['descrizione' => $vuota]), [])), 'nell\'email');
        }
        $senzaChiave = $this->richiesta();
        unset($senzaChiave['descrizione']);
        $this->assertNotContains('Breve descrizione', $etichette(VistaRichiesta::righe($senzaChiave, [])));
        $this->assertContains('Breve descrizione', $etichette(RiepilogoRichiesta::righe($this->richiesta(), [])), 'nell\'email di una richiesta di prima');
        // anche con il contenuto nascosto dall'amministratore resta al suo posto
        $nascosto = new ConfigurazioneCampi(null, [['chiave' => 'contenuto', 'etichetta' => null, 'aiuto' => null, 'obbligatorio' => null, 'visibile' => 0, 'ordine' => null]], []);
        $righe = $etichette(VistaRichiesta::righe($this->richiesta(['contenuto' => '']), [], '../', $nascosto));
        $this->assertSame((int) array_search('Sottotitolo', $righe, true) + 1, array_search('Breve descrizione', $righe, true));
    }

    public function testCopiaTuttoHaLaDescrizioneSoloSeCE(): void
    {
        $this->assertSame("Titolo\n\nSotto\n\nIl testo.", VistaRichiesta::testoDaCopiare(['titolo' => 'Titolo', 'sottotitolo' => 'Sotto', 'contenuto' => '<p>Il testo.</p>', 'descrizione' => null]));
        $this->assertSame("Titolo\n\nIl testo.\n\nUna serata.", VistaRichiesta::testoDaCopiare(['titolo' => 'Titolo', 'contenuto' => '<p>Il testo.</p>', 'descrizione' => '<p>Una <b>serata</b>.</p>']));
    }

    public function testNienteDaCopiareSulleRigheVuoteESuiFile(): void
    {
        $file = [
            ['id' => 30, 'tipo' => 'locandina', 'nome_originale' => 'locandina.pdf', 'dimensione' => 2048],
            ['id' => 31, 'tipo' => 'allegato', 'nome_originale' => 'programma.pdf', 'dimensione' => 2048],
            ['id' => 32, 'tipo' => 'immagine', 'nome_originale' => 'foto.png', 'dimensione' => 2048],
        ];
        $c = $this->copie($this->richiesta(), $file);
        foreach (['Locandina', 'Altri allegati', 'Ulteriori immagini'] as $et) {
            $this->assertArrayHasKey($et, $c);
            $this->assertNull($c[$et], "$et: i file si scaricano, non si copiano");
        }
        $vuota = $this->richiesta([
            'modalita' => '', 'url_docente' => '', 'altri_link_docente' => " \n ", 'sottotitolo' => '   ', 'contenuto' => '<p>&nbsp;</p>', 'descrizione' => null,
            'per_cittadinanza' => 0, 'per_docenti' => 0, 'tag' => '', 'data_inizio_pubblicazione' => null, 'note' => '',
        ]);
        $this->assertSame(['Richiedente', 'Data dell\'evento', 'Titolo'], array_keys(array_filter($this->copie($vuota))));
        // le righe senza niente da copiare restano di due elementi
        foreach (VistaRichiesta::righe($vuota, []) as $r) {
            $this->assertContains(count($r), [2, 3]);
            if (str_contains($r[1], '—')) {
                $this->assertCount(2, $r, $r[0]);
            }
        }
    }

    public function testICampiAggiuntiSiCopianoComeSiLeggono(): void
    {
        $campo = static fn (int $n, string $tipo): array => ['chiave' => 'x_' . $n, 'etichetta' => "Campo $n", 'tipo' => $tipo, 'passo' => 6, 'visibile' => 1, 'obbligatorio' => 0, 'opzioni' => '', 'aiuto' => '', 'in_excel' => 0, 'intestazione_excel' => '', 'ordine' => null];
        $config = new ConfigurazioneCampi(null, [$campo(1, 'date'), $campo(2, 'url'), $campo(3, 'textarea')], []);
        $c = $this->copie($this->richiesta(['x_1' => '2026-12-09', 'x_2' => 'https://d.it/?q=1', 'x_3' => '']), [], $config);
        $this->assertSame('09/12/2026', $c['Campo 1']['testo']);
        $this->assertSame('https://d.it/?q=1', $c['Campo 2']['testo']);
        $this->assertNull($c['Campo 3']);
    }

    /** Il pulsante scrive testo e HTML in due attributi: con l'escape della pagina il browser li rilegge identici. */
    public function testNegliAttributiIlTestoTornaUguale(): void
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); // come $h di admin/pubblicazioni.php
        $x = $this->copie($this->richiesta([
            'note' => "\"><script>alert(1)</script> l'ultima &amp; basta\nfine", 'contenuto' => '<p>A <a href="https://e.it/?a=1&amp;b=2">"link"</a></p>',
        ]));
        foreach (['Note', 'Contenuto'] as $et) {
            $attributi = 'data-copia-testo="' . $h($x[$et]['testo']) . '"' . ($x[$et]['html'] !== null ? ' data-copia-html="' . $h($x[$et]['html']) . '"' : '');
            $this->assertStringNotContainsString('<', $attributi);
            $doc = new \DOMDocument();
            $doc->loadHTML('<?xml encoding="utf-8" ?><button ' . $attributi . '>Copia</button>', LIBXML_NOERROR | LIBXML_NOWARNING);
            $b = $doc->getElementsByTagName('button')->item(0);
            $this->assertSame($x[$et]['testo'], $b->getAttribute('data-copia-testo'));
            $this->assertSame((string) $x[$et]['html'], $b->getAttribute('data-copia-html'));
        }
    }
}
