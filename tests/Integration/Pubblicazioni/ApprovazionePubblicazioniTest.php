<?php

declare(strict_types=1);

namespace Tests\Integration\Pubblicazioni;

use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Storage\Upload;
use App\Pubblicazioni\AllegatiPubblicazioni;
use App\Pubblicazioni\ApprovazionePubblicazioni;
use App\Pubblicazioni\ImpostazioniPubblicazioni;
use App\Pubblicazioni\MigrazionePrimiApprovatori;
use App\Pubblicazioni\PersonePubblicazioni;
use App\Pubblicazioni\PubblicazioniRepository;
use App\Pubblicazioni\ServizioPubblicazioni;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\FileDiProva;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/**
 * Con MariaDB: i due passaggi (chi controlla → Direttore), con respinta in ognuno, il controllo che si salta se nessuno ha un account, gli informati all'invio che leggono e non decidono,
 * due che decidono insieme (vince il primo), il doppio clic con la fase vista, l'ingresso nel file Excel con le colonne precompilate (nella stessa transazione) e il flusso spento.
 */
final class ApprovazionePubblicazioniTest extends DatabaseDiProva
{
    private const DOCENTE = ['id' => 3, 'nome' => 'Maria', 'cognome' => 'Rossi', 'email' => 'maria.rossi@unical.it', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DOC'];
    private const DIRETTORE = ['id' => 10, 'nome' => 'Dario', 'cognome' => 'Direttore', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DIR'];
    private const FLORIANA = ['id' => 11, 'nome' => 'Floriana', 'cognome' => 'Mantovano', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-FLO'];
    private const PRIMO = ['id' => 13, 'nome' => 'Paola', 'cognome' => 'Primo', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-PRI'];
    private const PRIMO2 = ['id' => 14, 'nome' => 'Piero', 'cognome' => 'Secondo', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-PR2'];
    private const OPERATORE = ['id' => 4, 'nome' => 'Ugo', 'cognome' => 'Operatore', 'ruolo_id' => 4, 'ruoli_secondari' => ''];

    private Container $c;
    private string $cartella;

    protected function tabelle(): array
    {
        return [
            'pubblicazioni' => Definizioni::tabelle()['pubblicazioni'],
            'pubblicazioni_allegati' => Definizioni::tabelle()['pubblicazioni_allegati'],
            'pubblicazioni_campi' => Definizioni::tabelle()['pubblicazioni_campi'],
            'pubblicazioni_persone' => Definizioni::tabelle()['pubblicazioni_persone'],
            'personale_ateneo' => Definizioni::tabelle()['personale_ateneo'],
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100), persona_id VARCHAR(80) DEFAULT NULL, ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(255) DEFAULT \'\')',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
            'impostazioni_sistema' => "CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, pubblicazioni_email_notifica VARCHAR(500) NOT NULL DEFAULT 'comunicazione.dibest@unical.it', pubblicazioni_approvazione_attiva TINYINT(1) NOT NULL DEFAULT 0)",
        ];
    }

    protected function setUp(): void
    {
        if (self::$conn !== null) {
            self::$conn->query('DROP TABLE IF EXISTS `pubblicazioni_allegati`'); // punta a pubblicazioni (chiave esterna): va tolta per prima
        }
        parent::setUp();
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (6, 'Docenti')");
        $this->db->esegui('INSERT INTO impostazioni_sistema (id) VALUES (1)');
        foreach ([self::DOCENTE, self::DIRETTORE, self::FLORIANA, self::OPERATORE, self::PRIMO, self::PRIMO2] as $u) {
            $this->db->esegui('INSERT INTO utenti (id, nome, cognome, persona_id, ruolo_id, ruoli_secondari) VALUES (?, ?, ?, ?, ?, ?)', [$u['id'], $u['nome'], $u['cognome'], $u['persona_id'] ?? null, $u['ruolo_id'], $u['ruoli_secondari']]);
        }
        foreach ([['P-DIR', 'Dario', 'Direttore'], ['P-FLO', 'Floriana', 'Mantovano'], ['P-PRI', 'Paola', 'Primo'], ['P-PR2', 'Piero', 'Secondo'], ['P-SENZA', 'Sara', 'Senzaaccount']] as [$id, $n, $c]) {
            $this->db->esegui("INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)", [$id, $n, $c, strtolower($n . '.' . $c) . '@unical.it']);
        }
        $this->cartella = 'cache/prove_pubblicazioni_' . bin2hex(random_bytes(4)) . '/';
        $this->costruisci();
    }

    protected function tearDown(): void
    {
        $dir = dirname(__DIR__, 3) . '/' . $this->cartella;
        if (is_dir($dir)) {
            foreach (glob($dir . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        FileDiProva::pulisci();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function dati(): array
    {
        return [
            'data_evento' => '2026-12-05', 'url_docente' => 'https://www.unical.it/eventi/notte', 'titolo' => 'Notte dei ricercatori', 'sottotitolo' => 'Laboratori aperti',
            'contenuto' => '<p>Il testo completo.</p>', 'descrizione' => '<p>Una serata.</p>', 'modalita' => 'mista', 'per_cittadinanza' => '1', 'note' => '', 'tag' => '', 'data_inizio_pubblicazione' => '2026-11-20', 'social_testo' => 'Vieni alla Notte dei ricercatori',
        ];
    }

    private function inviata(): int
    {
        $esito = $this->c->get(ServizioPubblicazioni::class)->invia(self::DOCENTE, $this->dati(), ['locandina' => [FileDiProva::png('locandina.png')]]);
        $this->assertSame([], $esito['errori']);

        return $esito['id'];
    }

    /** Accende l'approvazione nel database e ricostruisce i servizi (le impostazioni si leggono una volta per Container). */
    private function accendi(): void
    {
        $this->db->esegui('UPDATE impostazioni_sistema SET pubblicazioni_approvazione_attiva = 1 WHERE id = 1');
        $this->costruisci();
    }

    private function costruisci(): void
    {
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-19 10:00:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/eventi'));
        $c->istanza(Mailer::class, new MailerFinto());
        $c->set(AllegatiPubblicazioni::class, fn (Container $c): AllegatiPubblicazioni => new AllegatiPubblicazioni($c->get(Upload::class), $c->get(Sito::class), $this->cartella, false));
        $this->c = $c;
    }

    private function persone(): PersonePubblicazioni
    {
        return $this->c->get(PersonePubblicazioni::class);
    }

    private function approvazione(): ApprovazionePubblicazioni
    {
        return $this->c->get(ApprovazionePubblicazioni::class);
    }

    /** Imposta le persone del flusso: PRIMO è informato all'invio per la Cittadinanza, FLORIANA controlla, DIRETTORE decide. */
    private function squadra(bool $conRevisore = true): void
    {
        $this->assertTrue($this->persone()->aggiungi('approvatore', 'P-PRI', 1, ['per_cittadinanza'])->riuscito);
        if ($conRevisore) {
            $this->assertTrue($this->persone()->aggiungi('revisore', 'P-FLO', 1)->riuscito);
        }
        $this->assertTrue($this->persone()->aggiungi('direttore', 'P-DIR', 1)->riuscito);
        $this->accendi();
    }

    /** @return array<string, mixed> */
    private function riga(int $id): array
    {
        return $this->c->get(PubblicazioniRepository::class)->perId($id);
    }

    private function approvaTutto(int $id): void
    {
        $this->assertTrue($this->approvazione()->approva($id, self::FLORIANA, 'da_rivedere')->riuscito);
        $this->assertTrue($this->approvazione()->approva($id, self::DIRETTORE, 'da_decidere')->riuscito);
    }

    public function testIDuePassaggiUnoDopoLAltroEPoiLaRigaEntraNelFileExcel(): void
    {
        $this->squadra();
        $id = $this->inviata();
        $this->assertSame('da_rivedere', $this->riga($id)['stato'], 'nasce subito da chi controlla');
        $this->assertSame(0, (int) $this->riga($id)['nel_monitoraggio']);
        $this->assertSame([], $this->approvazione()->daFare(self::DIRETTORE));
        $this->assertSame(1, $this->approvazione()->contaDaFare(self::FLORIANA));

        $due = $this->approvazione()->approva($id, self::FLORIANA, 'da_rivedere');
        $this->assertTrue($due->riuscito, $due->messaggio);
        $p = $this->riga($id);
        $this->assertSame(['da_decidere', 11, 0], [$p['stato'], (int) $p['rivista_da'], (int) $p['nel_monitoraggio']], 'prima del Direttore non è ancora nel file Excel');
        $this->assertSame([], $this->approvazione()->decise(self::DIRETTORE), 'e ancora non è «decisa»');

        $tre = $this->approvazione()->approva($id, self::DIRETTORE, 'da_decidere');
        $this->assertTrue($tre->riuscito, $tre->messaggio);
        $p = $this->riga($id);
        $this->assertSame(['ricevuta', 10, '2026-11-19 10:00:00', ''], [$p['stato'], (int) $p['decisa_da'], $p['decisa_il'], $p['respinta_motivo']]);
        // nella stessa transazione: dentro il file Excel e colonne precompilate
        $this->assertSame([1, '2026-11-19 10:00:00', 10], [(int) $p['nel_monitoraggio'], $p['monitoraggio_dal'], (int) $p['monitoraggio_da']]);
        $this->assertSame(['https://www.unical.it/eventi/notte', 'SI'], [$p['d_url_pubblicazione'], $p['l_dest_cittadinanza']]);
        $this->assertSame([], $this->approvazione()->inAttesa());
        $storia = array_column($this->approvazione()->storia($p), 'esito', 'passo');
        $this->assertSame(['da_rivedere' => 'fatto', 'da_decidere' => 'fatto'], $storia);
        $this->assertSame(2, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richieste di pubblicazione: approvata'"), 'una voce nel registro per passaggio');
    }

    public function testUnaColonnaGiaCompilataNonSiSovrascriveEntrandoNelFileExcel(): void
    {
        $this->squadra();
        $id = $this->inviata();
        $this->db->esegui("UPDATE pubblicazioni SET d_url_pubblicazione = 'https://gia.compilato.it' WHERE id = ?", [$id]);
        $this->approvaTutto($id);
        $p = $this->riga($id);
        $this->assertSame('https://gia.compilato.it', $p['d_url_pubblicazione'], 'quella già scritta resta');
        $this->assertSame('SI', $p['l_dest_cittadinanza'], 'le altre vuote si riempiono');
    }

    public function testChiEInformatoAllInvioLeggeLeRichiesteDelleSueVociENonDecideNiente(): void
    {
        $this->squadra();
        $this->assertTrue($this->persone()->aggiungi('approvatore', 'P-PR2', 1, ['per_docenti'])->riuscito);
        $id = $this->inviata();   // solo Cittadinanza
        $sv = $this->c->get(ServizioPubblicazioni::class);
        $p = $this->riga($id);

        $this->assertTrue($sv->puoVedere(self::PRIMO, $p));
        $this->assertFalse($sv->puoVedere(self::PRIMO2, $p), 'chi è informato di un\'altra voce non la vede, né i suoi file');
        $this->assertSame([$id], array_map('intval', array_column($this->approvazione()->perConoscenza(self::PRIMO), 'id')));
        $this->assertSame([], $this->approvazione()->perConoscenza(self::PRIMO2));
        $this->assertSame([], $this->approvazione()->perConoscenza(self::FLORIANA), 'chi decide ha il suo elenco');
        foreach ([self::PRIMO, self::PRIMO2] as $chi) {
            $this->assertTrue($this->approvazione()->puoLeggere($chi));
            $this->assertFalse($this->approvazione()->puoApprovare($chi));
            $this->assertFalse($this->approvazione()->puoDecidere($chi, $p));
            $this->assertSame(0, $this->approvazione()->contaDaFare($chi));
            foreach (['da_approvare', 'da_rivedere', 'da_decidere'] as $fase) {
                $this->assertFalse($this->approvazione()->approva($id, $chi, $fase)->riuscito);
                $this->assertFalse($this->approvazione()->respingi($id, $chi, 'Non mi piace', $fase)->riuscito);
            }
        }
        $this->assertFalse($this->approvazione()->puoLeggere(self::OPERATORE));
        $this->assertSame('da_rivedere', $this->riga($id)['stato'], 'niente di quanto sopra ha cambiato la richiesta');
        // si toglie sempre, anche con una richiesta in attesa: non la ferma
        $this->assertTrue($this->persone()->togli('approvatore', 'P-PRI')->riuscito);
    }

    public function testLeRichiesteFermeAlPrimoApprovatorePassanoAvantiConLaMigrazione(): void
    {
        $this->squadra();
        $id = $this->inviata();
        $altra = $this->inviata();
        $this->db->esegui("UPDATE pubblicazioni SET stato = 'da_approvare' WHERE id = ?", [$id]);
        $this->assertSame(1, MigrazionePrimiApprovatori::esegui($this->db));
        $this->assertSame(['da_rivedere', 'da_rivedere'], [$this->riga($id)['stato'], $this->riga($altra)['stato']]);
        // senza nessuno che controlla va al Direttore; le altre non si toccano
        $this->db->esegui("DELETE FROM pubblicazioni_persone WHERE ruolo = 'revisore'");
        $this->db->esegui("UPDATE pubblicazioni SET stato = 'da_approvare' WHERE id = ?", [$id]);
        $this->assertSame(1, MigrazionePrimiApprovatori::esegui($this->db));
        $this->assertSame(['da_decidere', 'da_rivedere'], [$this->riga($id)['stato'], $this->riga($altra)['stato']]);
        $this->assertSame(0, MigrazionePrimiApprovatori::esegui($this->db), 'ripetuta non fa niente');
    }

    public function testDueCheControllanoNeBastaUnoEIlSecondoLeggeChiHaFattoIlPassaggio(): void
    {
        $this->squadra();
        $this->assertTrue($this->persone()->aggiungi('revisore', 'P-PR2', 1)->riuscito);
        $id = $this->inviata();
        $this->assertCount(1, $this->approvazione()->daFare(self::FLORIANA));
        $this->assertCount(1, $this->approvazione()->daFare(self::PRIMO2));

        $this->assertTrue($this->approvazione()->approva($id, self::PRIMO2, 'da_rivedere')->riuscito);
        $this->assertSame('da_decidere', $this->riga($id)['stato']);
        $secondo = $this->approvazione()->approva($id, self::FLORIANA, 'da_rivedere');
        $this->assertFalse($secondo->riuscito);
        $this->assertStringContainsString('Questo passaggio l\'ha già fatto', $secondo->messaggio);
        $this->assertStringContainsString('Piero Secondo', $secondo->messaggio);
        $this->assertSame(14, (int) $this->riga($id)['rivista_da'], 'nel database resta il primo');
    }

    public function testUnPassaggioSenzaNessunoConUnAccountSiSalta(): void
    {
        // nessuno controlla: va dritta al Direttore (che non si salta mai)
        $this->assertTrue($this->persone()->aggiungi('approvatore', 'P-PRI', 1, ['per_cittadinanza'])->riuscito);
        $this->assertTrue($this->persone()->aggiungi('approvatore', 'P-SENZA', 1, ['per_docenti'])->riuscito, 'ha le voci ma nessun account');
        $this->assertTrue($this->persone()->aggiungi('direttore', 'P-DIR', 1)->riuscito);
        $this->accendi();
        $dati = ['per_cittadinanza' => '', 'per_docenti' => '1'] + $this->dati();
        $id = $this->c->get(ServizioPubblicazioni::class)->invia(self::DOCENTE, $dati, ['locandina' => [FileDiProva::png('locandina.png')]])['id'];
        $this->assertSame('da_decidere', $this->riga($id)['stato']);
        $storia = array_column($this->approvazione()->storia($this->riga($id)), 'esito', 'passo');
        $this->assertSame(['da_rivedere' => 'saltato', 'da_decidere' => 'attesa'], $storia);
        $this->assertTrue($this->approvazione()->approva($id, self::DIRETTORE, 'da_decidere')->riuscito);
        $this->assertSame(1, (int) $this->riga($id)['nel_monitoraggio']);

        // con chi controlla, invece, il Direttore aspetta il controllo
        $this->assertTrue($this->persone()->aggiungi('revisore', 'P-FLO', 1)->riuscito);
        $altra = $this->c->get(ServizioPubblicazioni::class)->invia(self::DOCENTE, $dati, ['locandina' => [FileDiProva::png('locandina.png')]])['id'];
        $this->assertSame('da_rivedere', $this->riga($altra)['stato']);
        $this->assertTrue($this->approvazione()->approva($altra, self::FLORIANA, 'da_rivedere')->riuscito);
        $this->assertSame('da_decidere', $this->riga($altra)['stato']);
    }

    public function testChiStaInDueRuoliEPremeDueVolteNonApprovaAncheIlPassaggioDopo(): void
    {
        // Dario controlla ed è anche il Direttore
        $this->assertTrue($this->persone()->aggiungi('revisore', 'P-DIR', 1)->riuscito);
        $this->assertTrue($this->persone()->aggiungi('direttore', 'P-DIR', 1)->riuscito);
        $this->accendi();
        $id = $this->inviata();

        $this->assertTrue($this->approvazione()->approva($id, self::DIRETTORE, 'da_rivedere')->riuscito);
        $this->assertFalse($this->approvazione()->approva($id, self::DIRETTORE, 'da_rivedere')->riuscito, 'il modulo di prima manda ancora la fase vista');
        $this->assertSame('da_decidere', $this->riga($id)['stato'], 'il doppio clic non ha fatto anche l\'approvazione finale');
        // una fase sconosciuta, vuota o che non c'è più non decide niente
        foreach (['', 'ricevuta', 'da_approvare'] as $fase) {
            $this->assertFalse($this->approvazione()->approva($id, self::DIRETTORE, $fase)->riuscito);
            $this->assertFalse($this->approvazione()->respingi($id, self::DIRETTORE, 'Motivo', $fase)->riuscito);
        }
        $this->assertSame('da_decidere', $this->riga($id)['stato']);
        $this->assertTrue($this->approvazione()->approva($id, self::DIRETTORE, 'da_decidere')->riuscito);
    }

    public function testRespingereInOgniPassaggioVuoleUnMotivoEResta(): void
    {
        $this->squadra();
        foreach ([['da_rivedere', self::FLORIANA, 0], ['da_decidere', self::DIRETTORE, 1]] as [$fase, $chi, $quanti]) {
            $id = $this->inviata();
            for ($i = 0; $i < $quanti; $i++) {
                $this->assertTrue($this->approvazione()->approva($id, self::FLORIANA, 'da_rivedere')->riuscito);
            }
            $this->assertFalse($this->approvazione()->respingi($id, $chi, '   ', $fase)->riuscito, 'il motivo è obbligatorio');
            $this->assertSame($fase, $this->riga($id)['stato'], 'un rifiuto senza motivo non cambia niente');
            $this->assertTrue($this->approvazione()->respingi($id, $chi, 'Manca la data di fine', $fase)->riuscito);
            $p = $this->riga($id);
            $this->assertSame(['respinta', (int) $chi['id'], 'Manca la data di fine', 0], [$p['stato'], (int) $p['decisa_da'], $p['respinta_motivo'], (int) $p['nel_monitoraggio']]);
            $this->assertStringContainsString('già stata respinta da', $this->approvazione()->approva($id, self::DIRETTORE, $fase)->messaggio);
            $this->assertStringContainsString('già stata respinta da', $this->approvazione()->respingi($id, self::DIRETTORE, 'Anch\'io', $fase)->messaggio);
            // la scheda mostra il rifiuto, non un\'approvazione del Direttore
            $this->assertNotContains('fatto', [array_column($this->approvazione()->storia($p), 'esito', 'passo')['da_decidere']]);
        }
        // il «no» di chi approva non si ribalta dalla scheda
        $sv = $this->c->get(ServizioPubblicazioni::class);
        $this->assertFalse($sv->aggiornaOperatori($id, ['stato' => 'ricevuta'], self::OPERATORE)->riuscito, 'chi lavora non riapre una richiesta respinta da chi approva');
        $this->assertSame('respinta', $this->riga($id)['stato']);
    }

    public function testDueDecidonoInsiemeVinceIlPrimoENelDatabaseRestaIlPrimo(): void
    {
        $this->squadra();
        $this->assertTrue($this->persone()->aggiungi('revisore', 'P-PR2', 1)->riuscito);
        $id = $this->inviata();
        $this->assertTrue($this->approvazione()->approva($id, self::FLORIANA, 'da_rivedere')->riuscito);
        $this->assertFalse($this->approvazione()->respingi($id, self::PRIMO2, 'Troppo tardi', 'da_rivedere')->riuscito);
        $p = $this->riga($id);
        $this->assertSame(['da_decidere', 11, null], [$p['stato'], (int) $p['rivista_da'], $p['decisa_da']], 'il rifiuto in ritardo non cambia niente');
        $this->assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richieste di pubblicazione: respinta'"));
    }

    public function testNonApprovaChiNonHaUnAccountCollegatoEIlPermessoNonVieneDallEmail(): void
    {
        $this->assertTrue($this->persone()->aggiungi('direttore', 'P-DIR', 1)->riuscito);
        $this->assertTrue($this->persone()->aggiungi('direttore', 'P-SENZA', 1)->riuscito); // anagrafe sì, account no
        $this->accendi();
        $id = $this->inviata();
        $this->assertSame('da_decidere', $this->riga($id)['stato']);

        foreach ([self::DOCENTE, self::OPERATORE, self::FLORIANA] as $non) {
            $this->assertFalse($this->approvazione()->puoApprovare($non));
            $this->assertFalse($this->approvazione()->approva($id, $non, 'da_decidere')->riuscito);
        }
        $this->assertTrue($this->approvazione()->puoApprovare(self::DIRETTORE));
        $this->assertSame('da_decidere', $this->riga($id)['stato']);
        $avvisi = array_column($this->persone()->elenco('direttore'), 'avvisi', 'persona_id');
        $this->assertSame([], $avvisi['P-DIR']);
        $this->assertStringContainsString('account collegato', implode(' ', $avvisi['P-SENZA']));
        $this->assertSame(1, $this->persone()->direttoriConAccount());
    }

    public function testApprovazioneSpentaOSenzaDirettoreConAccountLaRichiestaNasceRicevutaENonEntraDaSolaNelFileExcel(): void
    {
        // spenta (di partenza): come oggi
        $id = $this->inviata();
        $this->assertSame(['ricevuta', 0], [$this->riga($id)['stato'], (int) $this->riga($id)['nel_monitoraggio']]);
        // accesa ma senza nessun Direttore (anche con un informato e chi controlla): non resta bloccata
        $this->assertTrue($this->persone()->aggiungi('approvatore', 'P-PRI', 1, ['per_cittadinanza'])->riuscito);
        $this->assertTrue($this->persone()->aggiungi('revisore', 'P-FLO', 1)->riuscito);
        $this->accendi();
        $senza = $this->inviata();
        $this->assertSame(['ricevuta', 0], [$this->riga($senza)['stato'], (int) $this->riga($senza)['nel_monitoraggio']]);
        // e dal pannello non si accende senza un Direttore con account
        $this->db->esegui('UPDATE impostazioni_sistema SET pubblicazioni_approvazione_attiva = 0 WHERE id = 1');
        $this->assertArrayHasKey('approvazione_attiva', (new ImpostazioniPubblicazioni($this->db))->aggiorna(['approvazione_attiva' => true])['errori']);
        $this->persone()->aggiungi('direttore', 'P-SENZA', 1); // solo anagrafe: ancora niente account
        $this->assertArrayHasKey('approvazione_attiva', (new ImpostazioniPubblicazioni($this->db))->aggiorna(['approvazione_attiva' => true])['errori']);
        $this->persone()->aggiungi('direttore', 'P-DIR', 1);
        $this->assertSame([], (new ImpostazioniPubblicazioni($this->db))->aggiorna(['approvazione_attiva' => true])['errori']);
        // con una richiesta in attesa l'ultimo Direttore con account non si toglie (resterebbe bloccata); senza account sì
        $this->costruisci();
        $inAttesa = $this->inviata();
        $this->assertSame('da_rivedere', $this->riga($inAttesa)['stato']);
        $this->assertTrue($this->persone()->togli('direttore', 'P-SENZA')->riuscito);
        $this->assertFalse($this->persone()->togli('direttore', 'P-DIR')->riuscito);
        $this->approvaTutto($inAttesa);
        $this->assertTrue($this->persone()->togli('direttore', 'P-DIR')->riuscito);
    }

    public function testInAttesaNonVaNelFileExcelEDallaSchedaNonSiAggiraLApprovazione(): void
    {
        $this->squadra();
        $id = $this->inviata();
        $sv = $this->c->get(ServizioPubblicazioni::class);

        $this->assertFalse($sv->inviaAlMonitoraggio($id, self::OPERATORE)->riuscito);
        $this->assertFalse($sv->aggiornaOperatori($id, ['stato' => 'ricevuta'], self::OPERATORE)->riuscito, 'l\'operatore non approva dalla scheda');
        $this->assertFalse($sv->elimina($id, self::OPERATORE)->riuscito, 'in attesa non si elimina');
        $this->assertSame('da_rivedere', $this->riga($id)['stato']);
        // la vedono chi l'ha inviata, chi gestisce, chi sta nei passaggi e chi ne è informato; non un altro docente
        $p = $this->riga($id);
        $this->assertTrue($sv->puoVedere(self::DOCENTE, $p));
        $this->assertTrue($sv->puoVedere(self::PRIMO, $p));
        $this->assertTrue($sv->puoVedere(self::FLORIANA, $p), 'chi controlla la apre');
        $this->assertTrue($sv->puoVedere(self::DIRETTORE, $p), 'il Direttore la apre');
        $this->assertFalse($sv->puoVedere(self::PRIMO2, $p));
        $this->assertFalse($sv->puoVedere(['id' => 99, 'nome' => 'Altro', 'cognome' => 'Docente', 'persona_id' => 'P-ALTRO', 'ruolo_id' => 5, 'ruoli_secondari' => ''], $p));
        // approvata del tutto, ora è nel file Excel da sola
        $this->approvaTutto($id);
        $this->assertSame(1, (int) $this->riga($id)['nel_monitoraggio']);
        // la riga a mano dell'ufficio nasce sempre approvata
        $m = $sv->creaManuale(['data_evento' => '2026-12-01', 'richiedente' => 'Ufficio', 'titolo' => 'A mano', 'stato' => 'da_rivedere'], self::OPERATORE, ['locandina' => [FileDiProva::pdf()]]);
        $this->assertSame('ricevuta', $this->riga($m['id'])['stato']);
    }

    public function testUnInformatoNonVedeLeDecisioniSulleVociDegliAltri(): void
    {
        $this->assertTrue($this->persone()->aggiungi('approvatore', 'P-PRI', 1, ['per_cittadinanza'])->riuscito);
        $this->assertTrue($this->persone()->aggiungi('approvatore', 'P-PR2', 1, ['per_docenti'])->riuscito);
        $this->assertTrue($this->persone()->aggiungi('direttore', 'P-DIR', 1)->riuscito);
        $this->accendi();
        $id = $this->inviata();   // Cittadinanza
        $this->assertTrue($this->approvazione()->approva($id, self::DIRETTORE, 'da_decidere')->riuscito);
        $this->assertCount(1, $this->approvazione()->decise(self::PRIMO));
        $this->assertSame([], $this->approvazione()->decise(self::PRIMO2), 'non è una sua voce');
        $this->assertCount(1, $this->approvazione()->decise(self::DIRETTORE));
    }

    public function testLeRichiesteDiPrimaConInoltrataSiLeggonoAncora(): void
    {
        $this->squadra();
        $id = $this->inviata();
        $this->assertNull($this->approvazione()->inoltro($id));
        $this->db->esegui("UPDATE pubblicazioni SET stato = 'ricevuta', decisa_da = 10, decisa_il = '2026-10-01 09:00:00', inoltrata_da = 11, inoltrata_il = '2026-10-02 11:30:00', inoltro_nota = 'Prima il sito' WHERE id = ?", [$id]);
        $this->assertSame(['chi' => 'Floriana Mantovano', 'quando' => '2026-10-02 11:30:00', 'nota' => 'Prima il sito'], $this->approvazione()->inoltro($id));
        $storia = $this->approvazione()->storia($this->riga($id));
        $this->assertSame('Dario Direttore', $storia[1]['chi']);
        $this->assertSame('fatto', $storia[1]['esito']);
        $this->assertSame('saltato', $storia[0]['esito'], 'i passaggi di allora non c\'erano');
    }

    public function testSeLeColonnePrecompilateNonSiScrivonoLApprovazioneDelDirettoreNonSiSalva(): void
    {
        $this->squadra();
        $id = $this->inviata();
        $this->assertTrue($this->approvazione()->approva($id, self::FLORIANA, 'da_rivedere')->riuscito);
        $voci = (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richieste di pubblicazione: approvata'");

        // un trigger che dà errore quando cambia la colonna L (la «Cittadinanza» che l'ingresso nel file Excel precompila)
        self::$conn->query('DROP TRIGGER IF EXISTS prova_niente_colonna_l');
        $this->assertTrue((bool) self::$conn->query(
            "CREATE TRIGGER prova_niente_colonna_l BEFORE UPDATE ON pubblicazioni FOR EACH ROW BEGIN
                IF NOT (NEW.l_dest_cittadinanza <=> OLD.l_dest_cittadinanza) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'prova: colonna L rifiutata'; END IF;
             END"
        ), 'il trigger di prova si crea');
        try {
            $esito = $this->approvazione()->approva($id, self::DIRETTORE, 'da_decidere');
        } finally {
            self::$conn->query('DROP TRIGGER IF EXISTS prova_niente_colonna_l');
        }

        $this->assertFalse($esito->riuscito, 'l\'approvazione non si salva');
        $this->assertStringContainsString('Non è stato possibile salvare', $esito->messaggio);
        $p = $this->riga($id);
        $this->assertSame(['da_decidere', 0, null, null], [$p['stato'], (int) $p['nel_monitoraggio'], $p['decisa_da'], $p['decisa_il']], 'resta in attesa del Direttore e fuori dal file Excel');
        $this->assertSame($voci, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richieste di pubblicazione: approvata'"), 'e nessuna voce «approvata» nel registro');

        // tolto il trigger, riprovare funziona
        $this->assertTrue($this->approvazione()->approva($id, self::DIRETTORE, 'da_decidere')->riuscito);
        $this->assertSame(1, (int) $this->riga($id)['nel_monitoraggio']);
    }

    public function testElencoENumeroDiChiApprovaLeggonoLeListeUnaVoltaSola(): void
    {
        $this->squadra();
        $this->inviata();
        $conta = function (): array {
            $prima = Database::numeroQuery();
            $a = $this->approvazione()->daFare(self::FLORIANA);
            $b = $this->approvazione()->contaDaFare(self::FLORIANA);
            $c = $this->approvazione()->decise(self::DIRETTORE);

            return [Database::numeroQuery() - $prima, count($a), $b, count($c)];
        };
        [$conUna, $daFare, $numero] = $conta();
        $this->assertSame([1, 1], [$daFare, $numero]);

        for ($i = 0; $i < 4; $i++) {
            $this->inviata();
        }
        [$conCinque, $daFare, $numero] = $conta();
        $this->assertSame([5, 5], [$daFare, $numero], 'le cinque richieste si vedono tutte');
        $this->assertSame($conUna, $conCinque, 'ma le query non crescono con le richieste: i ruoli si leggono prima del ciclo');
    }

    public function testLUltimoChiControllaNonSiToglieConRichiesteDaControllare(): void
    {
        $this->squadra();
        $id = $this->inviata();
        $esito = $this->persone()->togli('revisore', 'P-FLO');
        $this->assertFalse($esito->riuscito, 'resterebbe una richiesta in attesa di nessuno');
        $this->assertTrue($this->approvazione()->approva($id, self::FLORIANA, 'da_rivedere')->riuscito);
        $this->assertTrue($this->persone()->togli('revisore', 'P-FLO')->riuscito);
    }
}
