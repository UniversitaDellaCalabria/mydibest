<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Auth\Flash;
use App\Http\ControlloAccesso;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Rotta;
use App\Http\Vista;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaAllegatoRichiestaRisorsa;
use App\Portale\Pagine\PaginaRichiestaRisorsa;
use App\Risorse\ServizioRichieste;

/**
 * Le due pagine delle richieste ai laboratori a campioni (R4a) provate senza browser, con Richiesta::finta(): il modulo (invio buono, risorsa a orario o
 * che non c'è = 404, errori che riaprono il modulo con quello che era scritto), la scheda (richiedente, referente, estraneo 403 anche col codice giusto,
 * azione non permessa da un POST a mano rifiutata, token CSRF preteso dal Nucleo) e il download dell'allegato (estraneo: «File non trovato.»).
 * Modello come PaginaGestisciRisorsaTest: database di prova, modelli VERI in una radice temporanea con testate finte.
 */
final class PaginaRichiestaRisorsaTest extends RichiesteBase
{
    private const MODELLI = ['viste/pubblico/richiesta_risorsa_modulo.php', 'viste/pubblico/richiesta_risorsa_scheda.php'];

    private string $radiceVista = '';
    private ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    private array $layoutPrima = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceVista = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pagina_richiesta_' . bin2hex(random_bytes(4));
        mkdir($this->radiceVista . '/viste/pubblico', 0777, true);
        foreach (self::MODELLI as $m) {
            copy(RADICE_SITO . '/' . $m, $this->radiceVista . '/' . $m);   // i modelli VERI
        }
        file_put_contents($this->radiceVista . '/header.php', '<?php echo "<html><title>" . htmlspecialchars($page_cfg[\'titolo\'] ?? \'\') . "</title><body>"; ?>');
        file_put_contents($this->radiceVista . '/footer.php', '</body></html>');
        $this->radicePrima = Vista::usaRadice($this->radiceVista);
        $this->layoutPrima = Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
    }

    protected function tearDown(): void
    {
        Vista::usaRadice($this->radicePrima);
        Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        self::togliCartella($this->radiceVista);
        parent::tearDown();
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $post @param array<string, mixed> $file */
    private function pagina(int $utenteId, string $metodo = 'GET', array $query = [], array $post = [], array $file = []): Risposta
    {
        unset($this->sessione->dati['utente_id']);
        if ($utenteId > 0) {
            $this->sessione->dati['utente_id'] = $utenteId;
        }
        $post += $metodo === 'POST' ? ['csrf_token' => $this->csrf()->token()] : [];

        return $this->c->get(PaginaRichiestaRisorsa::class)(Richiesta::finta($metodo, '/richiesta_risorsa.php', $query, $post, '', [], $file));
    }

    private function modulo(int $utenteId, string $risorsa = 'Microscopio', array $post = [], array $file = []): Risposta
    {
        $id = $this->ris[$risorsa] ?? 99999;

        return $this->pagina($utenteId, 'POST', ['risorsa' => $id], $post + ['risorsa' => $id, 'titolo' => 'Analisi XRF', 'numero_campioni' => '6', 'descrizione' => 'Rocce'], $file);
    }

    /** Maria invia una richiesta e se ne ha il codice. */
    private function richiestaDiMaria(): string
    {
        $r = $this->modulo(self::MARIA);
        self::assertSame(303, $r->codice());

        return (string) $this->db->valore('SELECT codice FROM richieste_risorse ORDER BY id DESC LIMIT 1');
    }

    private function scheda(int $utenteId, string $codice, string $metodo = 'GET', array $post = [], array $file = []): Risposta
    {
        return $this->pagina($utenteId, $metodo, ['c' => $codice], $post + ['c' => $codice], $file);
    }

    // ───────────────────────────── Il modulo ─────────────────────────────

    public function testIlModuloSiApreAChiPuoChiedere(): void
    {
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [json_encode([['etichetta' => 'Tipo di analisi', 'tipo' => 'text', 'opzioni' => '', 'obbligatorio' => true, 'aiuto' => '']], JSON_UNESCAPED_UNICODE), $this->ris['Microscopio']]);

        $r = $this->pagina(self::MARIA, 'GET', ['risorsa' => $this->ris['Microscopio']]);

        self::assertSame(200, $r->codice());
        self::assertStringContainsString('<title>Invia una richiesta</title>', $r->corpo());
        self::assertStringContainsString('Invia una richiesta: Microscopio', $r->corpo());
        self::assertStringContainsString('in ordine di arrivo', $r->corpo(), 'la riga che spiega come funziona');
        self::assertStringContainsString('name="titolo"', $r->corpo());
        self::assertStringContainsString('name="numero_campioni"', $r->corpo());
        self::assertStringContainsString('Tipo di analisi', $r->corpo(), 'i campi personalizzati della risorsa');
        self::assertStringContainsString('name="campo_c1"', $r->corpo());
        self::assertStringContainsString('enctype="multipart/form-data"', $r->corpo());
        self::assertStringContainsString('name="allegati[]"', $r->corpo());
        self::assertStringContainsString('name="csrf_token"', $r->corpo());
    }

    public function testUnInvioBuonoCreaLaRichiestaEPortaAllaScheda(): void
    {
        $r = $this->modulo(self::MARIA, 'Microscopio', [], ['allegati' => $this->file('campioni.pdf')]);

        self::assertSame(303, $r->codice());
        $q = $this->db->riga('SELECT * FROM richieste_risorse');
        self::assertSame('richiesta_risorsa.php?c=' . $q['codice'], $r->intestazione('Location'));
        self::assertSame(['inviata', 'Analisi XRF', 6, 7], [$q['stato'], $q['titolo'], (int) $q['numero_campioni'], (int) $q['utente_id']]);
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM richieste_risorse_messaggi WHERE allegato_nome = 'campioni.pdf'"), 'il file arrivato dal modulo');
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richiesta a una risorsa: inviata' AND utente_id = 7"), 'resta nel registro');
        self::assertSame(['rita@x.it'], $this->destinatari());
        self::assertStringContainsString('Richiesta inviata', $this->c->get(Flash::class)->html(), 'e il messaggio per chi ha chiesto');
    }

    public function testUnaRisorsaAOrarioOChePonCeNonRiceveRichieste(): void
    {
        $orario = $this->modulo(self::MARIA, 'Laser');
        $inesistente = $this->modulo(self::MARIA, 'non esiste');
        $get = $this->pagina(self::MARIA, 'GET', ['risorsa' => $this->ris['Laser']]);

        foreach ([$orario, $inesistente, $get] as $r) {
            self::assertSame(404, $r->codice());
            self::assertStringContainsString('Questa risorsa non riceve richieste.', $r->corpo());
        }
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));
        $this->db->esegui('UPDATE risorse SET attiva = 0 WHERE id = ?', [$this->ris['Microscopio']]);
        self::assertSame(404, $this->modulo(self::MARIA)->codice(), 'neanche una risorsa non attiva');
    }

    public function testUnAreaNascostaLaProvaSoloChiLaGestisce(): void
    {
        $this->db->esegui('ALTER TABLE pagine_eventi ADD COLUMN visibile TINYINT DEFAULT 1');
        $this->db->esegui('UPDATE pagine_eventi SET visibile = 0 WHERE id = ?', [self::AREA1]);

        $maria = $this->pagina(self::MARIA, 'GET', ['risorsa' => $this->ris['Microscopio']]);
        self::assertSame(404, $maria->codice(), 'l\'area nascosta non c\'è per chi non la gestisce');
        self::assertStringContainsString('Questa risorsa non riceve richieste.', $maria->corpo());

        $gestore = $this->pagina(2, 'GET', ['risorsa' => $this->ris['Microscopio']]);
        self::assertSame(200, $gestore->codice(), 'il gestore dell\'area la prova prima di renderla visibile');
        self::assertStringContainsString('name="titolo"', $gestore->corpo());
    }

    public function testChiNonPuoPrenotareLaRisorsaTrovaUn403(): void
    {
        $this->db->esegui("UPDATE risorse SET accesso = 'docenti' WHERE id = ?", [$this->ris['Microscopio']]);

        $r = $this->modulo(self::MARIA);

        self::assertSame(403, $r->codice());
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));
        self::assertSame(200, $this->pagina(1, 'GET', ['risorsa' => $this->ris['Microscopio']])->codice(), 'l\'amministratore sì');
    }

    public function testNonCollegatoVaAlLoginETornaQui(): void
    {
        $modulo = $this->pagina(0, 'GET', ['risorsa' => $this->ris['Microscopio']]);
        $scheda = $this->pagina(0, 'GET', ['c' => 'RQ-ABCDEF01']);

        self::assertSame(302, $modulo->codice());
        self::assertSame('saml_login.php?redirect=' . urlencode('richiesta_risorsa.php?risorsa=' . $this->ris['Microscopio']), $modulo->intestazione('Location'));
        self::assertSame('saml_login.php?redirect=' . urlencode('richiesta_risorsa.php?c=RQ-ABCDEF01'), $scheda->intestazione('Location'));
    }

    public function testUnErroreRiapreIlModuloConQuelloCheEraScritto(): void
    {
        $r = $this->modulo(self::MARIA, 'Microscopio', ['titolo' => 'Analisi <b>XRF</b>', 'numero_campioni' => 'tanti', 'descrizione' => 'Rocce di Sila']);

        self::assertSame(422, $r->codice());
        self::assertStringContainsString('La richiesta non è stata inviata', $r->corpo());
        self::assertStringContainsString('Indica quanti campioni', $r->corpo());
        self::assertStringContainsString('Analisi &lt;b&gt;XRF&lt;/b&gt;', $r->corpo(), 'il titolo scritto torna nel campo, escapato');
        self::assertStringContainsString('Rocce di Sila', $r->corpo());
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));
    }

    public function testUnFileNonAmmessoRiapreIlModuloESenzaDiscoSporco(): void
    {
        $r = $this->modulo(self::MARIA, 'Microscopio', [], ['allegati' => $this->file('virus.exe', 'MZ....')]);

        self::assertSame(422, $r->codice());
        self::assertStringContainsString('virus.exe', $r->corpo());
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));
        self::assertSame([], glob($this->radiceFile . '/uploads/richieste_risorse/*') ?: []);
    }

    public function testDopoDieciInviBastaPerUnPoco(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(303, $this->modulo(self::MARIA)->codice());
        }
        $r = $this->modulo(self::MARIA);

        self::assertSame(429, $r->codice());
        self::assertStringContainsString('troppe richieste', $r->corpo());
        self::assertSame(10, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));
    }

    // ───────────────────────────── La scheda ─────────────────────────────

    public function testLaSchedaVistaDaChiHaChiesto(): void
    {
        $codice = $this->richiestaDiMaria();

        $r = $this->scheda(self::MARIA, $codice);

        self::assertSame(200, $r->codice());
        self::assertStringContainsString('Richiesta ' . $codice, $r->corpo());
        self::assertStringContainsString('Analisi XRF', $r->corpo());
        self::assertStringContainsString('Inviata', $r->corpo());
        self::assertStringContainsString('value="annulla"', $r->corpo(), 'chi ha chiesto può annullare');
        self::assertStringNotContainsString('value="prendi_in_carico"', $r->corpo(), 'ma non prendere in carico');
        self::assertStringNotContainsString('value="respingi"', $r->corpo());
        self::assertStringContainsString('name="testo"', $r->corpo(), 'e può scrivere');
        self::assertStringContainsString('Richiesta inviata.', $r->corpo(), 'la cronologia');
    }

    public function testLaSchedaVistaDalReferenteInDueStati(): void
    {
        $codice = $this->richiestaDiMaria();

        $inviata = $this->scheda(3, $codice);
        self::assertSame(200, $inviata->codice());
        self::assertStringContainsString('value="prendi_in_carico"', $inviata->corpo());
        self::assertStringContainsString('name="consegna"', $inviata->corpo(), 'la data stimata è obbligatoria');
        self::assertStringContainsString('value="respingi"', $inviata->corpo());
        self::assertStringNotContainsString('value="annulla"', $inviata->corpo(), 'annullare spetta a chi ha chiesto');
        self::assertStringContainsString('Gestisci la risorsa', $inviata->corpo());

        $prese = $this->scheda(3, $codice, 'POST', ['azione' => 'prendi_in_carico', 'consegna' => '2026-12-20']);
        self::assertSame(303, $prese->codice());
        $presa = $this->scheda(3, $codice);
        self::assertStringContainsString('Presa in carico', $presa->corpo());
        self::assertStringContainsString('20/12/2026', $presa->corpo());
        self::assertStringContainsString('value="inizia"', $presa->corpo());
        self::assertStringContainsString('value="aggiorna_stima"', $presa->corpo());
        self::assertStringNotContainsString('value="prendi_in_carico"', $presa->corpo());
    }

    public function testChiNonCentraTrovaUn403AncheColCodiceGiusto(): void
    {
        $codice = $this->richiestaDiMaria();

        $estraneo = $this->scheda(4, $codice);
        $altraArea = $this->scheda(5, $codice);
        $inesistente = $this->scheda(1, 'RQ-NONESISTE');

        foreach ([$estraneo, $altraArea] as $r) {
            self::assertSame(403, $r->codice());
            self::assertStringContainsString('riservata a chi l&#039;ha inviata e a chi gestisce la risorsa', $r->corpo());
            self::assertStringNotContainsString('Analisi XRF', $r->corpo());
        }
        self::assertSame(403, $inesistente->codice());
        self::assertSame($estraneo->corpo(), $inesistente->corpo(), 'stesso messaggio: non si scopre quali richieste esistono');
        // e un POST fatto a mano da un estraneo non fa niente
        $this->scheda(4, $codice, 'POST', ['azione' => 'prendi_in_carico', 'consegna' => '2026-12-20']);
        $this->scheda(4, $codice, 'POST', ['azione' => 'messaggio', 'testo' => 'ciao']);
        self::assertSame('inviata', (string) $this->db->valore('SELECT stato FROM richieste_risorse'));
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse_messaggi'));
    }

    public function testUnaAzioneNonPermessaDaUnPostAMano(): void
    {
        $codice = $this->richiestaDiMaria();

        // Maria prova a prendersi in carico la richiesta, a respingerla e a segnarla pronta
        foreach (['prendi_in_carico', 'respingi', 'pronta', 'inizia', 'chiudi', 'azione_inventata'] as $azione) {
            $r = $this->scheda(self::MARIA, $codice, 'POST', ['azione' => $azione, 'consegna' => '2026-12-20', 'motivo' => 'per scherzo']);
            self::assertSame(422, $r->codice(), $azione);
            self::assertStringContainsString('class="alert alert-danger"', $r->corpo(), $azione);
        }
        self::assertSame('inviata', (string) $this->db->valore('SELECT stato FROM richieste_risorse'));
        self::assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione LIKE 'Richiesta a una risorsa: %' AND azione <> 'Richiesta a una risorsa: inviata'"));

        // e Rita non può annullare per conto di Maria
        self::assertSame(422, $this->scheda(3, $codice, 'POST', ['azione' => 'annulla'])->codice());
        self::assertSame('inviata', (string) $this->db->valore('SELECT stato FROM richieste_risorse'));
    }

    public function testPresaInCaricoSenzaDataRiapreLaSchedaConLErrore(): void
    {
        $codice = $this->richiestaDiMaria();

        $r = $this->scheda(3, $codice, 'POST', ['azione' => 'prendi_in_carico', 'consegna' => '']);

        self::assertSame(422, $r->codice());
        self::assertStringContainsString('Indica la data di consegna stimata', $r->corpo());
        self::assertSame('inviata', (string) $this->db->valore('SELECT stato FROM richieste_risorse'));
    }

    public function testIlReferenteRespingeConMotivoEMariaLoVede(): void
    {
        $codice = $this->richiestaDiMaria();

        $r = $this->scheda(3, $codice, 'POST', ['azione' => 'respingi', 'motivo' => 'Strumento fermo.']);

        self::assertSame(303, $r->codice());
        self::assertSame('richiesta_risorsa.php?c=' . $codice, $r->intestazione('Location'));
        $maria = $this->scheda(self::MARIA, $codice);
        self::assertStringContainsString('Respinta', $maria->corpo());
        self::assertStringContainsString('Strumento fermo.', $maria->corpo());
        self::assertStringNotContainsString('name="testo"', $maria->corpo(), 'finita: niente più messaggi');
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richiesta a una risorsa: respingi' AND utente_id = 3"));
    }

    public function testUnMessaggioConAllegatoEntraNellaCronologia(): void
    {
        $codice = $this->richiestaDiMaria();
        $this->mailer->inviate = [];

        $r = $this->scheda(self::MARIA, $codice, 'POST', ['azione' => 'messaggio', 'testo' => 'Ecco il modulo'], ['allegato' => $this->file('modulo.pdf')]);

        self::assertSame(303, $r->codice());
        $vista = $this->scheda(3, $codice);
        self::assertStringContainsString('Ecco il modulo', $vista->corpo());
        self::assertStringContainsString('modulo.pdf', $vista->corpo());
        self::assertStringContainsString('richiesta_allegato.php?id=', $vista->corpo());
        self::assertSame(['rita@x.it'], $this->destinatari());
        $vuoto = $this->scheda(self::MARIA, $codice, 'POST', ['azione' => 'messaggio', 'testo' => '']);
        self::assertSame(422, $vuoto->codice());
        self::assertStringContainsString('Scrivi un messaggio o allega un file.', $vuoto->corpo());
    }

    public function testIlNucleoPretendeIlTokenPrimaDiCostruireLaPagina(): void
    {
        $rotta = array_values(array_filter(Rotte::elenco(), static fn (Rotta $x): bool => $x->percorso === 'richiesta_risorsa'));
        self::assertCount(1, $rotta, 'la rotta c\'è nella tabella');
        $sempreSi = new class implements ControlloAccesso {
            public function verifica(Rotta $rotta, Richiesta $richiesta): bool|Risposta
            {
                return true;   // l'accesso alle pagine pubbliche lo decide la pagina: qui si prova il token
            }
        };
        $nucleo = new Nucleo($this->c, $rotta, $sempreSi, $this->csrf(), $this->c->get(Flash::class), RADICE_SITO);
        $codice = $this->richiestaDiMaria();
        $this->sessione->dati = ['utente_id' => 3];
        $campi = ['azione' => 'prendi_in_carico', 'c' => $codice, 'consegna' => '2026-12-20'];

        $senza = $nucleo->servi(Richiesta::finta('POST', '/richiesta_risorsa.php', ['c' => $codice], $campi));
        self::assertSame(403, $senza->codice());
        $sbagliato = $nucleo->servi(Richiesta::finta('POST', '/richiesta_risorsa.php', ['c' => $codice], $campi + ['csrf_token' => 'sbagliato']));
        self::assertSame(403, $sbagliato->codice());
        self::assertSame('inviata', (string) $this->db->valore('SELECT stato FROM richieste_risorse'), 'senza il token giusto non cambia niente');

        $buono = $nucleo->servi(Richiesta::finta('POST', '/richiesta_risorsa.php', ['c' => $codice], $campi + ['csrf_token' => $this->csrf()->token()]));
        self::assertSame(303, $buono->codice());
        self::assertSame('presa_in_carico', (string) $this->db->valore('SELECT stato FROM richieste_risorse'));
    }

    public function testLeRotteDelleDuePagineCisonoEHannoUnGuscio(): void
    {
        $percorsi = array_map(static fn (Rotta $x): string => $x->percorso, Rotte::elenco());
        foreach (['richiesta_risorsa', 'richiesta_allegato'] as $p) {
            self::assertContains($p, $percorsi);
            self::assertStringContainsString('Nucleo::serviFile', (string) file_get_contents(RADICE_SITO . '/' . $p . '.php'), "$p.php è un guscio");
        }
    }

    // ───────────────────────────── L'allegato ─────────────────────────────

    private function allegato(int $utenteId, int $id): Risposta
    {
        unset($this->sessione->dati['utente_id']);
        if ($utenteId > 0) {
            $this->sessione->dati['utente_id'] = $utenteId;
        }

        return $this->c->get(PaginaAllegatoRichiestaRisorsa::class)(Richiesta::finta('GET', '/richiesta_allegato.php', ['id' => $id]));
    }

    public function testLAllegatoSiScaricaSoloSeSiVedeLaRichiesta(): void
    {
        $this->modulo(self::MARIA, 'Microscopio', [], ['allegati' => $this->file('campioni.pdf')]);
        $mid = (int) $this->db->valore("SELECT id FROM richieste_risorse_messaggi WHERE allegato_file <> ''");

        $maria = $this->allegato(self::MARIA, $mid);
        self::assertSame(200, $maria->codice());
        self::assertNotNull($maria->percorsoFile());
        self::assertFileExists((string) $maria->percorsoFile());
        self::assertSame(200, $this->allegato(3, $mid)->codice(), 'il referente');

        $estraneo = $this->allegato(4, $mid);
        $inesistente = $this->allegato(4, 9999);
        self::assertSame(404, $estraneo->codice());
        self::assertSame('File non trovato.', $estraneo->corpo());
        self::assertSame($estraneo->corpo(), $inesistente->corpo(), 'non si dice se il file esiste');
        self::assertSame(404, $this->allegato(5, $mid)->codice(), 'il gestore di un\'altra area');
        self::assertSame(302, $this->allegato(0, $mid)->codice(), 'non collegato: login');
        self::assertSame('saml_login.php?redirect=' . urlencode('richiesta_allegato.php?id=' . $mid), $this->allegato(0, $mid)->intestazione('Location'));
        self::assertSame(404, $this->allegato(3, 0)->codice());
    }

    public function testIlServizioEIlContainerSiTrovanoInsieme(): void
    {
        self::assertInstanceOf(ServizioRichieste::class, $this->c->get(ServizioRichieste::class));
    }
}
