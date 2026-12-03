<?php

declare(strict_types=1);

namespace Tests\Unit\Pubblicazioni;

use App\Pubblicazioni\RegolePubblicazione;
use PHPUnit\Framework\TestCase;
use Tests\Doppi\FileDiProva;

final class RegolePubblicazioneTest extends TestCase
{
    private const OGGI = '2026-11-19';

    protected function tearDown(): void
    {
        FileDiProva::pulisci();
    }

    /** Una richiesta completa e corretta, con le sovrascritture indicate. @param array<string, mixed> $cambi @return array<string, mixed> */
    private function dati(array $cambi = []): array
    {
        return array_merge([
            'data_evento' => '2026-12-05',
            'url_docente' => 'https://www.unical.it/eventi/notte-dei-ricercatori',
            'altri_link_docente' => '',
            'titolo' => 'Notte dei ricercatori',
            'sottotitolo' => 'Laboratori aperti al pubblico',
            'contenuto' => '<p>Il testo completo.</p>',
            'modalita' => 'presenza',
            'per_cittadinanza' => '1',
            'note' => 'nessuna',
            'tag' => 'DIBEST, notizie',
            'data_inizio_pubblicazione' => self::OGGI,
            'social' => '0',
        ], $cambi);
    }

    /** @return array{allegati: list<array<string, mixed>>, immagini: list<array<string, mixed>>} */
    private function file(): array
    {
        return ['locandina' => [FileDiProva::pdf('locandina.pdf')], 'allegati' => [], 'immagini' => []];
    }

    public function testRichiestaCompletaSenzaErrori(): void
    {
        $this->assertSame([], RegolePubblicazione::valida($this->dati(), $this->file(), self::OGGI));
    }

    public function testObbligatoriTuttiTranneFacoltativi(): void
    {
        $vuoti = array_fill_keys(['data_evento', 'url_docente', 'titolo', 'sottotitolo', 'contenuto', 'modalita', 'note', 'tag', 'data_inizio_pubblicazione'], '');
        $e = RegolePubblicazione::valida(array_merge($vuoti, ['per_cittadinanza' => '']), ['allegati' => [], 'immagini' => []], self::OGGI);
        foreach (['data_evento', 'titolo', 'sottotitolo', 'contenuto', 'modalita', 'data_inizio_pubblicazione', 'destinatari', 'locandina', 'social'] as $k) {
            $this->assertArrayHasKey($k, $e, "manca l'errore per $k");
        }
        // URL, note e tag sono facoltativi di partenza; gli altri link, gli altri allegati e le immagini pure
        foreach (['url_docente', 'note', 'tag', 'altri_link_docente', 'allegati', 'immagini'] as $k) {
            $this->assertArrayNotHasKey($k, $e, "$k è facoltativo");
        }
    }

    public function testUrlNoteETagVuotiPassano(): void
    {
        $e = RegolePubblicazione::valida($this->dati(['url_docente' => '', 'note' => '', 'tag' => '']), $this->file(), self::OGGI);
        $this->assertSame([], $e);
        // facoltativi non vuol dire senza controllo: l'indirizzo, se c'è, deve essere un indirizzo
        $this->assertArrayHasKey('url_docente', RegolePubblicazione::valida($this->dati(['url_docente' => 'non-un-url']), $this->file(), self::OGGI));
    }

    public function testLocandinaObbligatoriaEUnicaDelTipoGiusto(): void
    {
        $senza = RegolePubblicazione::valida($this->dati(), ['allegati' => [FileDiProva::pdf()], 'immagini' => []], self::OGGI);
        $this->assertSame(['locandina' => 'Carica la locandina (un file PDF, JPG o PNG).'], $senza, 'un altro allegato non la sostituisce');
        $due = RegolePubblicazione::valida($this->dati(), ['locandina' => [FileDiProva::pdf('a.pdf'), FileDiProva::pdf('b.pdf')]], self::OGGI);
        $this->assertStringContainsString('un file solo', $due['locandina'] ?? '');
        $this->assertStringContainsString('PDF, JPG o PNG', RegolePubblicazione::valida($this->dati(), ['locandina' => [FileDiProva::testo('finta.pdf')]], self::OGGI)['locandina'] ?? '');
        foreach ([FileDiProva::pdf('l.pdf'), FileDiProva::jpg('l.jpg'), FileDiProva::png('l.png')] as $ok) {
            $this->assertSame([], RegolePubblicazione::valida($this->dati(), ['locandina' => [$ok]], self::OGGI), $ok['name']);
        }
        // anche le righe a mano dal pannello la chiedono (deciso in revisione di P1)
        $tre = ['data_evento' => '2026-10-01', 'richiedente' => 'X Y', 'titolo' => 'T'];
        $this->assertSame(['locandina' => 'Carica la locandina (un file PDF, JPG o PNG).'], RegolePubblicazione::valida($tre, [], self::OGGI, true));
        $this->assertSame([], RegolePubblicazione::valida($tre, ['locandina' => [FileDiProva::pdf()]], self::OGGI, true));
        // «almeno un altro allegato» solo se lo dicono le impostazioni
        $this->assertArrayHasKey('allegati', RegolePubblicazione::valida($this->dati(), $this->file(), self::OGGI, false, ['allegati_obbligatori' => true]));
    }

    public function testIndirizzoNonDibestDaErroreConLElencoDelleVoci(): void
    {
        $pagine = [['nome' => 'Home del DiBEST', 'indirizzo' => 'https://dibest.unical.it'], ['nome' => 'Facebook', 'indirizzo' => 'https://www.facebook.com/dibest.unical']];
        $valida = fn (array $dati) => RegolePubblicazione::valida(RegolePubblicazione::conPagine($dati, $pagine), $this->file(), self::OGGI, false, [], [], $pagine);
        $base = $this->dati(['url_docente' => '']);
        // le caselle dell'elenco e, insieme, un'altra pagina del DiBEST
        $this->assertSame([], $valida($base + ['pagine_scelte' => ['https://dibest.unical.it', 'https://www.facebook.com/dibest.unical'], 'altra_pagina' => 'https://didattica.dibest.unical.it/corsi']));
        $this->assertSame([], $valida($base), 'facoltativo: nessuna casella, nessun indirizzo');
        // un indirizzo Unical generico, un altro ateneo, un nome che finisce in unical.it senza il punto
        foreach (['https://www.unical.it/eventi/x', 'https://www.unical.it/dibest', 'https://dibest.altrosito.it', 'https://dibestunical.it', 'https://unical.it/dibest'] as $storto) {
            $e = $valida($base + ['altra_pagina' => $storto]);
            $this->assertSame(RegolePubblicazione::MESSAGGIO_NON_DIBEST, $e['url_docente'] ?? '', $storto);
        }
        // un indirizzo non completo, e una casella che non è dell'elenco (modulo manomesso) viene trattata come altra pagina
        $this->assertStringContainsString('http://', $valida($base + ['altra_pagina' => 'dibest.unical.it'])['url_docente'] ?? '');
        $this->assertSame(RegolePubblicazione::MESSAGGIO_NON_DIBEST, $valida($base + ['pagine_scelte' => ['https://sito-esterno.it']])['url_docente'] ?? '');
        // con l'elenco vuoto il campo resta com'è: qualunque indirizzo completo va bene
        $this->assertSame([], RegolePubblicazione::valida($this->dati(['url_docente' => 'https://www.unical.it/eventi/x']), $this->file(), self::OGGI));
        // le pagine scelte diventano un indirizzo per riga
        $this->assertSame("https://dibest.unical.it\nhttps://didattica.dibest.unical.it", RegolePubblicazione::conPagine(['pagine_scelte' => ['https://dibest.unical.it'], 'altra_pagina' => ' https://didattica.dibest.unical.it '], $pagine)['url_docente']);
    }

    public function testSottotitoloAlCarattereEsattoConLettereAccentate(): void
    {
        $settantacinque = str_repeat('à', 70) . ' èìòù';   // 75 caratteri (spazio incluso), più di 75 byte
        $this->assertSame(75, mb_strlen($settantacinque));
        $this->assertArrayNotHasKey('sottotitolo', RegolePubblicazione::valida($this->dati(['sottotitolo' => $settantacinque]), $this->file(), self::OGGI));
        $e = RegolePubblicazione::valida($this->dati(['sottotitolo' => $settantacinque . 'ù']), $this->file(), self::OGGI);
        $this->assertStringContainsString('76 caratteri', $e['sottotitolo']);
    }

    /** La «Breve descrizione» non c'è più: quello che arriva si ignora, non si controlla e non finisce tra i dati da salvare. */
    public function testLaDescrizioneInviataSiIgnora(): void
    {
        $dati = $this->dati(['descrizione' => str_repeat('x', 5000)]);
        $this->assertSame([], RegolePubblicazione::valida($dati, $this->file(), self::OGGI));
        $this->assertArrayNotHasKey('descrizione', RegolePubblicazione::normalizza($dati));
        $this->assertNotContains('descrizione', RegolePubblicazione::CAMPI_DOCENTE);
    }

    public function testContenutoAlCarattereEsattoSenzaContareLaFormattazione(): void
    {
        $testo = str_repeat('é', 160) . ' città!!!!';   // 170 caratteri
        $this->assertSame(170, mb_strlen($testo));
        $html = '<p><strong>' . mb_substr($testo, 0, 50) . '</strong><em>' . mb_substr($testo, 50) . '</em></p>';
        $this->assertSame(170, RegolePubblicazione::lunghezzaTesto($html));
        // le entità contano un carattere solo
        $this->assertSame(5, RegolePubblicazione::lunghezzaTesto('a &amp; b'));
    }

    public function testContenutoVuotoTroppoLungoERidottoAllHtmlSemplice(): void
    {
        $vuoto = RegolePubblicazione::valida($this->dati(['contenuto' => '<p> </p>']), $this->file(), self::OGGI);
        $this->assertSame(['contenuto' => 'Scrivi il contenuto.'], $vuoto);

        $testo = str_repeat('è', 3000);
        $this->assertArrayNotHasKey('contenuto', RegolePubblicazione::valida($this->dati(['contenuto' => '<p><strong>' . $testo . '</strong></p>']), $this->file(), self::OGGI), 'al limite esatto, la formattazione non conta');
        $e = RegolePubblicazione::valida($this->dati(['contenuto' => $testo . 'à']), $this->file(), self::OGGI);
        $this->assertSame('Il contenuto ha 3001 caratteri: al massimo 3000, spazi inclusi.', $e['contenuto']);
        $this->assertArrayHasKey('contenuto', RegolePubblicazione::valida($this->dati(['contenuto' => 'abc']), $this->file(), self::OGGI, false, ['max_contenuto' => 2]), 'vale il limite scelto');

        $d = RegolePubblicazione::normalizza($this->dati(['contenuto' => '<p onclick="x()">Ciao <em>tutti</em><script>alert(1)</script></p>']));
        $this->assertStringNotContainsString('script', (string) $d['contenuto']);
        $this->assertStringNotContainsString('onclick', (string) $d['contenuto']);
        $this->assertStringContainsString('<em>tutti</em>', (string) $d['contenuto']);
    }

    public function testAlmenoUnDestinatario(): void
    {
        $e = RegolePubblicazione::valida($this->dati(['per_cittadinanza' => '']), $this->file(), self::OGGI);
        $this->assertArrayHasKey('destinatari', $e);
        foreach (['per_studenti', 'per_docenti', 'per_pta'] as $k) {
            $this->assertArrayNotHasKey('destinatari', RegolePubblicazione::valida($this->dati(['per_cittadinanza' => '', $k => '1']), $this->file(), self::OGGI), $k);
        }
    }

    public function testIndirizziWeb(): void
    {
        foreach (['www.unical.it', 'ftp://unical.it/file', 'javascript:alert(1)', 'https://', 'unical'] as $sbagliato) {
            $this->assertArrayHasKey('url_docente', RegolePubblicazione::valida($this->dati(['url_docente' => $sbagliato]), $this->file(), self::OGGI), $sbagliato);
        }
        $this->assertArrayNotHasKey('url_docente', RegolePubblicazione::valida($this->dati(['url_docente' => 'http://dibest.unical.it/pagina?id=3']), $this->file(), self::OGGI));
        // altri link: facoltativi, uno per riga, tutti validi
        $ok = "https://a.unical.it/uno\nhttps://b.unical.it/due";
        $this->assertArrayNotHasKey('altri_link_docente', RegolePubblicazione::valida($this->dati(['altri_link_docente' => $ok]), $this->file(), self::OGGI));
        $this->assertSame($ok, RegolePubblicazione::normalizza($this->dati(['altri_link_docente' => "https://a.unical.it/uno\r\n\r\nhttps://b.unical.it/due "]))['altri_link_docente']);
        $this->assertNull(RegolePubblicazione::normalizza($this->dati())['altri_link_docente']);
        $e = RegolePubblicazione::valida($this->dati(['altri_link_docente' => "https://a.unical.it/uno\nwww.b.it"]), $this->file(), self::OGGI);
        $this->assertStringContainsString('www.b.it', $e['altri_link_docente']);
    }

    public function testDate(): void
    {
        $this->assertArrayHasKey('data_inizio_pubblicazione', RegolePubblicazione::valida($this->dati(['data_inizio_pubblicazione' => '2026-11-18']), $this->file(), self::OGGI), 'ieri');
        $this->assertArrayNotHasKey('data_inizio_pubblicazione', RegolePubblicazione::valida($this->dati(['data_inizio_pubblicazione' => '2027-01-10']), $this->file(), self::OGGI));
        $this->assertArrayHasKey('data_inizio_pubblicazione', RegolePubblicazione::valida($this->dati(['data_inizio_pubblicazione' => '2026-02-30']), $this->file(), self::OGGI), 'data inesistente');
        $this->assertArrayHasKey('data_evento', RegolePubblicazione::valida($this->dati(['data_evento' => '05/12/2026']), $this->file(), self::OGGI));
        // l'evento può essere già passato (si pubblica anche il resoconto)
        $this->assertArrayNotHasKey('data_evento', RegolePubblicazione::valida($this->dati(['data_evento' => '2026-10-01']), $this->file(), self::OGGI));
    }

    public function testModalitaTraLeTre(): void
    {
        foreach (['presenza', 'online', 'mista'] as $m) {
            $this->assertArrayNotHasKey('modalita', RegolePubblicazione::valida($this->dati(['modalita' => $m]), $this->file(), self::OGGI), $m);
        }
        $this->assertArrayHasKey('modalita', RegolePubblicazione::valida($this->dati(['modalita' => 'ibrida']), $this->file(), self::OGGI));
    }

    public function testTipiDiFileControllatiSulContenuto(): void
    {
        $ok = ['locandina' => [FileDiProva::pdf()], 'allegati' => [FileDiProva::pdf(), FileDiProva::jpg('foto.JPG'), FileDiProva::png()], 'immagini' => [FileDiProva::jpg(), FileDiProva::png()]];
        $this->assertSame([], RegolePubblicazione::valida($this->dati(), $ok, self::OGGI));
        // un testo chiamato .pdf, un PNG chiamato .pdf, un Word
        foreach ([FileDiProva::testo('finto.pdf'), FileDiProva::png('immagine.pdf'), FileDiProva::testo('lettera.docx')] as $f) {
            $e = RegolePubblicazione::valida($this->dati(), ['locandina' => [FileDiProva::pdf()], 'allegati' => [$f]], self::OGGI);
            $this->assertStringContainsString('PDF, JPG o PNG', $e['allegati'] ?? '', $f['name']);
        }
        // le immagini solo JPG o PNG: un PDF non va
        $e = RegolePubblicazione::valida($this->dati(), ['locandina' => [FileDiProva::pdf()], 'immagini' => [FileDiProva::pdf('anteprima.pdf')]], self::OGGI);
        $this->assertStringContainsString('JPG o PNG', $e['immagini'] ?? '');
        // file troppo grande o non arrivato
        $grande = FileDiProva::pdf();
        $grande['size'] = 11 * 1024 * 1024;
        $this->assertStringContainsString('troppo grande', RegolePubblicazione::valida($this->dati(), ['locandina' => [$grande]], self::OGGI)['locandina'] ?? '');
        $rotto = ['name' => 'x.pdf', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 0];
        $this->assertStringContainsString('non è arrivato', RegolePubblicazione::valida($this->dati(), ['locandina' => [$rotto]], self::OGGI)['locandina'] ?? '');
    }

    public function testRigheAManoBastanoDataRichiedenteTitoloELocandina(): void
    {
        $tre = ['data_evento' => '2026-10-01', 'richiedente' => 'Verdi Paolo', 'titolo' => 'Iniziativa arrivata per email'];
        $this->assertSame([], RegolePubblicazione::valida($tre, ['locandina' => [FileDiProva::pdf()]], self::OGGI, true));
        // senza i tre campi e senza locandina
        $e = RegolePubblicazione::valida([], [], self::OGGI, true);
        $this->assertSame(['data_evento', 'richiedente', 'titolo', 'locandina'], array_keys($e));
        // il form del docente invece vuole tutto (il richiedente lì viene dall'account, non si controlla)
        $form = RegolePubblicazione::valida($tre, [], self::OGGI);
        $this->assertArrayNotHasKey('richiedente', $form);
        foreach (['sottotitolo', 'contenuto', 'modalita', 'destinatari', 'data_inizio_pubblicazione', 'locandina'] as $k) {
            $this->assertArrayHasKey($k, $form, $k);
        }
        foreach (['url_docente', 'note', 'tag', 'allegati'] as $k) {
            $this->assertArrayNotHasKey($k, $form, "$k è facoltativo");
        }
    }

    public function testRigheAManoQuelloCheECompilatoSiControllaLoStesso(): void
    {
        $base = ['data_evento' => '2026-10-01', 'richiedente' => 'Verdi Paolo', 'titolo' => 'Iniziativa'];
        $sbagliati = [
            'url_docente' => 'www.unical.it', 'altri_link_docente' => 'ftp://x.it', 'sottotitolo' => str_repeat('à', 76),
            'contenuto' => str_repeat('è', 3001), 'modalita' => 'ibrida', 'data_inizio_pubblicazione' => '2026-02-30',
        ];
        $e = RegolePubblicazione::valida($base + $sbagliati, ['locandina' => [FileDiProva::pdf()], 'allegati' => [FileDiProva::testo('x.pdf')], 'immagini' => [FileDiProva::pdf()]], self::OGGI, true);
        $this->assertSame(array_merge(array_keys($sbagliati), ['allegati', 'immagini']), array_keys($e));
        $this->assertArrayNotHasKey('destinatari', $e, 'a mano nessun destinatario obbligatorio');
    }

    public function testDataDiInizioPassataAccettataAManoRifiutataNelForm(): void
    {
        $ieri = ['data_inizio_pubblicazione' => '2026-11-18'];
        $this->assertArrayHasKey('data_inizio_pubblicazione', RegolePubblicazione::valida($this->dati($ieri), $this->file(), self::OGGI));
        $loc = ['locandina' => [FileDiProva::pdf()]];
        $this->assertArrayNotHasKey('data_inizio_pubblicazione', RegolePubblicazione::valida($this->dati($ieri + ['richiedente' => 'Verdi Paolo']), $loc, self::OGGI, true));
        $this->assertSame([], RegolePubblicazione::valida($this->dati($ieri + ['richiedente' => 'Verdi Paolo']), $loc, self::OGGI, true));
    }

    public function testAlMassimoDieciAllegatiEDieciImmagini(): void
    {
        $dieci = array_map(static fn (int $i): array => FileDiProva::pdf("a$i.pdf"), range(1, 10));
        $foto = array_map(static fn (int $i): array => FileDiProva::png("f$i.png"), range(1, 10));
        $loc = [FileDiProva::pdf('locandina.pdf')];
        $this->assertSame([], RegolePubblicazione::valida($this->dati(), ['locandina' => $loc, 'allegati' => $dieci, 'immagini' => $foto], self::OGGI));
        $e = RegolePubblicazione::valida($this->dati(), ['locandina' => $loc, 'allegati' => array_merge($dieci, [FileDiProva::pdf()]), 'immagini' => array_merge($foto, [FileDiProva::jpg()])], self::OGGI);
        $this->assertSame('Puoi caricare al massimo 10 allegati.', $e['allegati'] ?? '');
        $this->assertSame('Puoi caricare al massimo 10 immagini.', $e['immagini'] ?? '');
        // anche nelle righe a mano
        $this->assertArrayHasKey('allegati', RegolePubblicazione::valida($this->dati(['richiedente' => 'X Y']), ['locandina' => $loc, 'allegati' => array_merge($dieci, [FileDiProva::pdf()])], self::OGGI, true));
    }

    public function testAllegatiFacoltativiPerLeRigheAMano(): void
    {
        $this->assertArrayNotHasKey('allegati', RegolePubblicazione::valida($this->dati(['richiedente' => 'X Y']), ['locandina' => [FileDiProva::pdf()], 'allegati' => []], self::OGGI, true));
        // ma se ci sono, il tipo si controlla lo stesso
        $this->assertArrayHasKey('allegati', RegolePubblicazione::valida($this->dati(['richiedente' => 'X Y']), ['locandina' => [FileDiProva::pdf()], 'allegati' => [FileDiProva::testo('x.pdf')]], self::OGGI, true));
    }

    public function testSocialSiONoEIlTestoSoloConIlSi(): void
    {
        $this->assertSame('Scegli se pubblicare anche sui social: Sì o No.', RegolePubblicazione::valida($this->dati(['social' => '']), $this->file(), self::OGGI)['social'] ?? '');
        $copertina = $this->file() + ['social_copertina' => [FileDiProva::png('copertina.png')]];
        // Sì senza testo (anche solo spazi)
        $e = RegolePubblicazione::valida($this->dati(['social' => '1', 'social_testo' => "  \r\n "]), $copertina, self::OGGI);
        $this->assertSame(['social_testo' => 'Scrivi il testo per i social.'], $e);
        // al carattere esatto; un a capo conta uno
        $giusto = str_repeat('è', 249) . "\r\n" . str_repeat('à', 250);
        $this->assertSame([], RegolePubblicazione::valida($this->dati(['social' => '1', 'social_testo' => $giusto]), $copertina, self::OGGI));
        $e = RegolePubblicazione::valida($this->dati(['social' => '1', 'social_testo' => $giusto . 'ù']), $copertina, self::OGGI);
        $this->assertSame('Il testo per i social ha 501 caratteri: al massimo 500, spazi inclusi.', $e['social_testo'] ?? '');
        // il limite è quello delle impostazioni
        $e = RegolePubblicazione::valida($this->dati(['social' => '1', 'social_testo' => 'Ciao a tutti']), $copertina, self::OGGI, false, ['max_social_testo' => 5]);
        $this->assertSame(['social_testo'], array_keys($e));
    }

    public function testConLaLocandinaPdfLaCopertinaSiDeveCaricare(): void
    {
        $si = $this->dati(['social' => '1', 'social_testo' => 'Vieni alla Notte dei ricercatori']);
        $this->assertSame(['social_copertina' => RegolePubblicazione::MESSAGGIO_LOCANDINA_PDF], RegolePubblicazione::valida($si, $this->file(), self::OGGI));
        // con la locandina immagine la copertina è facoltativa
        $this->assertSame([], RegolePubblicazione::valida($si, ['locandina' => [FileDiProva::png('locandina.PNG')]], self::OGGI));
        $this->assertSame([], RegolePubblicazione::valida($si, $this->file() + ['social_copertina' => [FileDiProva::png('c.png')]], self::OGGI));
        // solo JPG o PNG veri, e uno solo
        $e = RegolePubblicazione::valida($si, $this->file() + ['social_copertina' => [FileDiProva::pdf('c.pdf')]], self::OGGI);
        $this->assertStringContainsString('JPG o PNG', $e['social_copertina'] ?? '');
        $this->assertArrayHasKey('social_copertina', RegolePubblicazione::valida($si, $this->file() + ['social_copertina' => [FileDiProva::testo('c.jpg')]], self::OGGI));
        $due = $this->file() + ['social_copertina' => [FileDiProva::png('a.png'), FileDiProva::png('b.png')]];
        $this->assertSame('La copertina è un file solo.', RegolePubblicazione::valida($si, $due, self::OGGI)['social_copertina'] ?? '');
        // senza locandina si dice solo che manca la locandina
        $this->assertSame(['locandina'], array_keys(RegolePubblicazione::valida($si, [], self::OGGI)));
    }

    public function testConNoTestoECopertinaSiIgnorano(): void
    {
        $dati = $this->dati(['social' => '0', 'social_testo' => str_repeat('x', 5000)]);
        $this->assertSame([], RegolePubblicazione::valida($dati, $this->file() + ['social_copertina' => [FileDiProva::testo('c.exe')]], self::OGGI));
        $d = RegolePubblicazione::normalizza($dati);
        $this->assertSame([0, null], [$d['social'], $d['social_testo']]);
        // senza risposta o con un valore inventato: null; la domanda nascosta azzera tutto; nella riga a mano non si chiede
        $this->assertNull(RegolePubblicazione::normalizza($this->dati(['social' => 'forse']))['social']);
        $nascosta = RegolePubblicazione::normalizza($this->dati(['social' => '1', 'social_testo' => 'a']), ['social', 'social_testo', 'social_copertina']);
        $this->assertSame([null, null], [$nascosta['social'], $nascosta['social_testo']]);
        $this->assertSame([], RegolePubblicazione::valida($this->dati(['social' => '', 'richiedente' => 'X Y']), $this->file(), self::OGGI, true));
        $this->assertSame([], RegolePubblicazione::valida($this->dati(['social' => '']), $this->file(), self::OGGI, false, [], ['social' => ['visibile' => false]]));
    }

    public function testElencoDeiFileDaCaricamentoMultiplo(): void
    {
        $campo = [
            'name' => ['a.pdf', ''], 'type' => ['application/pdf', ''], 'tmp_name' => ['/tmp/a', ''], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], 'size' => [10, 0],
        ];
        $elenco = \App\Pubblicazioni\AllegatiPubblicazioni::elenco($campo);
        $this->assertCount(1, $elenco);
        $this->assertSame('a.pdf', $elenco[0]['name']);
        $this->assertSame([], \App\Pubblicazioni\AllegatiPubblicazioni::elenco([]));
    }
}
