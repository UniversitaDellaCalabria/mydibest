<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Abilitazioni\ModuliAree;
use App\Auth\AvvisoAmministratori;
use App\Core\Container;
use App\Core\Database;
use App\Core\Orologio;
use App\Core\Sito;
use App\Infrastructure\Mail\Mailer;
use App\Portale\Revisione\PromemoriaRevisione;
use App\Portale\Revisione\RaccoltaPermessi;
use App\Portale\Revisione\RimozionePermessi;
use App\Sistema\ImpostazioniSistemaRepository;
use Tests\Doppi\DidatticaModuliAree;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/** Revisione dei permessi: chi compare nella raccolta, cosa si toglie, l'avviso sugli amministratori e il promemoria ogni sei mesi. */
final class RevisionePermessiTest extends DatabaseDiProva
{
    private const ADESSO = '2026-11-29 10:00:00';

    private MailerFinto $mailer;
    private string $radice;

    protected function tabelle(): array
    {
        $tabelle = [
            'utenti' => "CREATE TABLE utenti (id INT AUTO_INCREMENT PRIMARY KEY, ruolo_id INT NOT NULL DEFAULT 5, ruoli_secondari VARCHAR(100) DEFAULT '', nome VARCHAR(100), cognome VARCHAR(100),
                email VARCHAR(150), codice_fiscale VARCHAR(20), matricola VARCHAR(50), matricola_studente VARCHAR(50), matricola_dipendente VARCHAR(50), ultimo_accesso DATETIME DEFAULT NULL,
                persona_id VARCHAR(80) DEFAULT NULL, email_personalizzata TINYINT(1) NOT NULL DEFAULT 0, email_verificata_il DATETIME DEFAULT NULL)",
            'ruoli' => 'CREATE TABLE ruoli (id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(100))',
            'pagine_eventi' => "CREATE TABLE pagine_eventi (id INT AUTO_INCREMENT PRIMARY KEY, titolo VARCHAR(200), gestore_utente_id INT DEFAULT 0, gestori_utenti_ids VARCHAR(255) DEFAULT '', permessi_gestori_json TEXT)",
            'eventi' => "CREATE TABLE eventi (id INT AUTO_INCREMENT PRIMARY KEY, pagina_id INT, titolo VARCHAR(200), tipo VARCHAR(20) DEFAULT 'evento', archiviato TINYINT(1) DEFAULT 0, gestori_utenti_ids VARCHAR(255) DEFAULT '', permessi_gestori_json TEXT)",
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT, azione VARCHAR(255), dettagli_json TEXT, indirizzo_ip VARCHAR(45), data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
        ];
        foreach (['abilitazioni_ambito', 'abilitazioni_attesa', 'uffici', 'uffici_persone', 'risorse', 'risorse_uffici', 'risorse_responsabili', 'didattica_consigli', 'didattica_consigli_persone',
            'sos_referenti', 'sos_aule', 'sos_studenti', 'pubblicazioni_persone', 'forms', 'forms_gestori', 'log_accessi',
            'progetti_dettagli', 'verbali_accessi', 'operatori_sostituzioni'] as $nome) {
            $tabelle[$nome] = self::tabellaVera($nome);
        }

        return $tabelle;
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$conn->query('DELETE FROM pubblicazioni'); // righe lasciate da altri test nello stesso database: una richiesta in attesa blocca la rimozione del Direttore
        $this->allineaColonne();
        $this->mailer = new MailerFinto();
        $this->radice = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'revisione_' . bin2hex(random_bytes(4));
        mkdir($this->radice);

        // 1 amministratore, 2 gestore di un'area, 3 abilitato alla FSL, 4 utente normale, 5 secondo amministratore (fermo da anni)
        $this->utente(1, 1, 'Anna', 'Admin', '2026-11-20 09:00:00');
        $this->utente(2, 5, 'Gino', 'Gestore', '2026-11-01 09:00:00');
        $this->utente(3, 4, 'Ada', 'Abilitata', '2026-11-01 09:00:00');
        $this->utente(4, 3, 'Nino', 'Normale', '2026-11-01 09:00:00');
        $this->utente(5, 4, 'Vera', 'Vecchia', '2024-01-10 09:00:00', '1');
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (2, 'Gestore Area/Evento')");
        $this->db->esegui("INSERT INTO pagine_eventi (id, titolo, permessi_gestori_json) VALUES (7, 'Orientamento', '{\"2\":[\"full\"]}')");
        $this->db->esegui("INSERT INTO abilitazioni_ambito (utente_id, tipo, pagina_id) VALUES (3, 'fsl', 0)");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->radice . '/cache/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->radice . '/cache');
        @rmdir($this->radice);
        parent::tearDown();
    }

    private function utente(int $id, int $ruolo, string $nome, string $cognome, string $ultimoAccesso, string $secondari = ''): void
    {
        $this->db->esegui('INSERT INTO utenti (id, ruolo_id, ruoli_secondari, nome, cognome, email, ultimo_accesso) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$id, $ruolo, $secondari, $nome, $cognome, strtolower($nome) . '@unical.it', $ultimoAccesso]);
    }

    private function contenitore(string $adesso = self::ADESSO): Container
    {
        $c = new Container();
        $db = $this->db;
        $mailer = $this->mailer;
        $radice = $this->radice;
        $c->set(Database::class, static fn (): Database => $db);
        $c->set(Mailer::class, static fn (): Mailer => $mailer);
        $c->set(Orologio::class, static fn (): Orologio => new OrologioFisso($adesso));
        $c->set(Sito::class, static fn (): Sito => new Sito($radice, 'https://portale.test/mydibest'));
        $c->set(ModuliAree::class, static fn (): ModuliAree => new DidatticaModuliAree());
        $c->istanza(\App\Anagrafi\ClientApiAteneo::class, new \Tests\Doppi\AnagrafiClientApiFinto());

        return $c;
    }

    /** @return array<string, array<string, mixed>> le righe della raccolta per chiave */
    private function permessi(): array
    {
        return array_column($this->contenitore()->get(RaccoltaPermessi::class)->tutti(), null, 'chiave');
    }

    public function testCompaionoAmministratoreGestoreEAbilitatoMaNonLUtenteNormale(): void
    {
        $this->db->esegui("INSERT INTO uffici (id, nome) VALUES (3, 'Didattica')");
        $this->db->esegui("INSERT INTO uffici_persone (id, ufficio_id, email, nominativo) VALUES (9, 3, 'senza@unical.it', 'Senza Account')");
        $this->db->esegui("INSERT INTO log_accessi (utente_id, created_at) VALUES (5, '2026-11-28 08:00:00'), (3, '2020-01-01 08:00:00')");

        $righe = $this->permessi();

        $this->assertEqualsCanonicalizing(['ruolo|1|1', 'ruolo|1|5', 'area|7|2', 'ambito|3|fsl|0', 'ufficio|9'], array_keys($righe));
        $this->assertSame('Amministratore del portale', $righe['ruolo|1|1']['permesso']);
        $this->assertStringContainsString('Orientamento', $righe['area|7|2']['permesso']);
        $this->assertNotContains(4, array_column($righe, 'utente_id'));
        // l'ultimo accesso è il più recente tra l'utente e il registro; senza account la persona è evidenziata
        $this->assertSame('2026-11-28 08:00:00', $righe['ruolo|1|5']['ultimo_accesso']);
        $this->assertFalse($righe['ruolo|1|5']['fermo']);
        $this->assertFalse($righe['ambito|3|fsl|0']['fermo']);
        $this->assertSame(0, $righe['ufficio|9']['utente_id']);
        $this->assertTrue($righe['ufficio|9']['fermo']);
    }

    public function testChiNonAccedeDaPiuDiDodiciMesiEFermo(): void
    {
        $this->assertTrue($this->permessi()['ruolo|1|5']['fermo']);
        $this->assertFalse($this->permessi()['ruolo|1|1']['fermo']);
    }

    public function testToglieIPermessiELoScriveNelRegistro(): void
    {
        $rimozione = $this->contenitore()->get(RimozionePermessi::class);

        $this->assertTrue($rimozione->togli('area|7|2', 1, '10.0.0.1')->riuscito);
        $this->assertTrue($rimozione->togli('ambito|3|fsl|0', 1, '10.0.0.1')->riuscito);

        $this->assertEqualsCanonicalizing(['ruolo|1|1', 'ruolo|1|5'], array_keys($this->permessi()));
        $this->assertSame(2, (int) $this->db->valore('SELECT COUNT(*) FROM log_attivita WHERE azione = ?', [RimozionePermessi::AZIONE]));
        $this->assertFalse($rimozione->togli('area|7|2', 1, '10.0.0.1')->riuscito, 'un permesso che non c\'è più');
        $this->assertSame([], $this->mailer->inviate);
    }

    /** Una riga per ogni fonte: tutte compaiono con la loro chiave e tutte si tolgono davvero (ogni ramo di RimozionePermessi). */
    public function testOgniTipoDiPermessoSiToglie(): void
    {
        $this->db->esegui("UPDATE utenti SET ruoli_secondari = '2', persona_id = 'p-4', matricola_studente = '111' WHERE id = 4");
        $this->db->esegui("INSERT INTO eventi (id, pagina_id, titolo, permessi_gestori_json) VALUES (11, 7, 'Open day', '{\"4\":[\"iscritti\"]}')");
        $this->db->esegui("INSERT INTO abilitazioni_attesa (id, email, pagina_id) VALUES (5, 'futuro@unical.it', 7)");
        $this->db->esegui("INSERT INTO uffici (id, nome) VALUES (3, 'Didattica')");
        $this->db->esegui("INSERT INTO uffici_persone (id, ufficio_id, email) VALUES (9, 3, 'nino@unical.it')");
        $this->db->esegui("INSERT INTO didattica_consigli (id, nome) VALUES (2, 'CdS Biologia')");
        $this->db->esegui("INSERT INTO didattica_consigli_persone (id, consiglio_id, ruolo, email) VALUES (6, 2, 'referente', 'nino@unical.it'), (7, 2, 'componente', 'ada@unical.it')");
        $this->db->esegui("INSERT INTO risorse (id, pagina_id, nome) VALUES (8, 7, 'Aula Magna')");
        $this->db->esegui("INSERT INTO risorse_responsabili (id, risorsa_id, persona_id) VALUES (12, 8, 'p-4')");
        $this->db->esegui("INSERT INTO sos_referenti (ambito, aula_id, persona_id, nominativo) VALUES ('riserva', NULL, 'p-4', 'Nino Normale')");
        $this->db->esegui("INSERT INTO sos_studenti (id, nome, cognome, matricola) VALUES (4, 'Nino', 'Normale', '111')");
        $this->db->esegui("INSERT INTO pubblicazioni_persone (ruolo, persona_id, destinatari) VALUES ('approvatore', 'p-4', 'per_docenti,per_pta'), ('revisore', 'p-4', ''), ('direttore', 'p-4', ''), ('ufficio', 'p-4', '')");
        $this->db->esegui("INSERT INTO forms (id, codice, titolo) VALUES (13, 'abc', 'Questionario')");
        $this->db->esegui('INSERT INTO forms_gestori (form_id, utente_id) VALUES (13, 4)');

        $attese = ['ruolo|2|4', 'attivita|11|7|4', 'attesa|5', 'ufficio|9', 'consiglio|6', 'risorsa|12', 'sosref|riserva|0|p-4', 'sosstud|4', 'pubbl|approvatore|p-4', 'pubbl|revisore|p-4', 'pubbl|direttore|p-4', 'form|13|4'];
        $righe = $this->permessi();
        foreach ($attese as $chiave) {
            $this->assertArrayHasKey($chiave, $righe);
        }
        $this->assertArrayNotHasKey('consiglio|7', $righe, 'un componente del consiglio non ha permessi in più');
        $this->assertSame(4, $righe['sosstud|4']['utente_id'], 'lo studente è riconosciuto dalla matricola');
        $this->assertStringContainsString('Docenti, Personale tecnico amministrativo', $righe['pubbl|approvatore|p-4']['permesso'], 'un informato all\'invio lo è solo per alcune voci: la revisione le mostra');
        $this->assertArrayNotHasKey('pubbl|ufficio|p-4', $righe, 'chi lavora e chi è informato ricevono solo email: nessun permesso');

        $rimozione = $this->contenitore()->get(RimozionePermessi::class);
        foreach ($attese as $chiave) {
            $esito = $rimozione->togli($chiave, 1, '');
            $this->assertTrue($esito->riuscito, "$chiave: $esito->messaggio");
        }

        $this->assertSame([], array_values(array_intersect($attese, array_keys($this->permessi()))));
    }

    public function testReferentiProprietariPasswordDeiVerbaliESostituzioni(): void
    {
        $this->db->esegui("INSERT INTO eventi (id, pagina_id, titolo) VALUES (11, 7, 'Open day')");
        $this->db->esegui('INSERT INTO progetti_dettagli (evento_id, referenti_json) VALUES (11, ?)',
            [json_encode([['ruolo' => 'Referente', 'nome' => 'Nino Normale', 'email' => 'nino@unical.it'], ['ruolo' => 'Tutor', 'nome' => 'Esterno', 'email' => 'e@esempio.it']])]);
        $this->db->esegui("INSERT INTO forms (id, codice, titolo, proprietario_id) VALUES (13, 'abc', 'Questionario', 4)");
        $this->db->esegui("INSERT INTO verbali_accessi (id, etichetta, scade_il) VALUES (2, 'Commissione', '2027-01-31'), (3, 'Vecchia', '2026-01-01')");
        $this->db->esegui("INSERT INTO uffici (id, nome) VALUES (3, 'Didattica')");
        $this->db->esegui("INSERT INTO uffici_persone (id, ufficio_id, op_id, email, nominativo) VALUES (9, 3, 1, 'ada@unical.it', 'Ada Abilitata'), (10, 3, 2, 'nino@unical.it', 'Nino Normale')");
        $this->db->esegui("INSERT INTO operatori_sostituzioni (id, op_id, sostituto_op_id, dal, al) VALUES (4, 1, 2, '2026-11-01', '2026-12-15'), (5, 1, 2, '2026-01-01', '2026-01-31')");

        $righe = $this->permessi();
        $referenti = array_values(array_filter(array_keys($righe), static fn (string $k): bool => str_starts_with($k, 'referente|11|')));
        $this->assertCount(2, $referenti);
        $this->assertStringContainsString('scade il 31/01/2027', $righe['verbali|2']['permesso']);
        $this->assertStringContainsString('al 15/12/2026', $righe['sostituzione|4']['permesso']);
        $this->assertSame(4, $righe['sostituzione|4']['utente_id']);
        $this->assertArrayNotHasKey('verbali|3', $righe, 'password scaduta');
        $this->assertArrayNotHasKey('sostituzione|5', $righe, 'sostituzione finita');

        $rimozione = $this->contenitore()->get(RimozionePermessi::class);
        $this->assertFalse($righe['formprop|13|4']['togli']);
        $this->assertFalse($rimozione->togli('formprop|13|4', 1, '')->riuscito, 'il proprietario non si toglie');
        foreach ([$referenti[0], 'verbali|2', 'sostituzione|4'] as $chiave) {
            $this->assertTrue($rimozione->togli($chiave, 1, '')->riuscito, $chiave);
        }

        $restano = $this->permessi();
        $this->assertSame([$referenti[1]], array_values(array_intersect($referenti, array_keys($restano))), 'si toglie solo il referente scelto');
        $this->assertArrayNotHasKey('verbali|2', $restano);
        $this->assertArrayNotHasKey('sostituzione|4', $restano);
        $this->assertSame(0, (int) $this->db->valore('SELECT attivo FROM verbali_accessi WHERE id = 2'));
    }

    public function testTogliereUnAmministratoreAvvisaTuttiGliAmministratori(): void
    {
        $rimozione = $this->contenitore()->get(RimozionePermessi::class);
        $this->assertFalse($rimozione->togli('ruolo|1|1', 1, '10.0.0.1')->riuscito, 'non da soli');

        $this->assertTrue($rimozione->togli('ruolo|1|5', 1, '10.0.0.1')->riuscito);

        $this->assertArrayNotHasKey('ruolo|1|5', $this->permessi());
        $this->assertEqualsCanonicalizing(['anna@unical.it', 'vera@unical.it'], array_column($this->mailer->inviate, 'a'), 'anche chi è stato tolto');
        $this->assertStringContainsString('non è più amministratore', $this->mailer->inviate[0]['oggetto']);
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM log_attivita WHERE azione = ?', [AvvisoAmministratori::TOLTO]));
    }

    public function testUnNuovoAmministratoreAncheTraIRuoliSecondariEAnnunciato(): void
    {
        $avviso = $this->contenitore()->get(AvvisoAmministratori::class);
        $prima = $this->db->riga('SELECT * FROM utenti WHERE id = 4');
        $destinatari = $avviso->destinatari();
        $this->assertNull($avviso->seCambiato($prima, $prima, $destinatari, 1, ''), 'nessun cambio, nessuna email');
        $this->db->esegui("UPDATE utenti SET ruoli_secondari = '1' WHERE id = 4");

        $this->assertSame(AvvisoAmministratori::NUOVO, $avviso->seCambiato($prima, $this->db->riga('SELECT * FROM utenti WHERE id = 4'), $destinatari, 1, '10.0.0.1'));

        $this->assertEqualsCanonicalizing(['anna@unical.it', 'vera@unical.it', 'nino@unical.it'], array_column($this->mailer->inviate, 'a'));
        $this->assertStringContainsString('Nino Normale', $this->mailer->inviate[0]['corpo']);
        $this->assertStringContainsString('Anna Admin', $this->mailer->inviate[0]['corpo']);
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM log_attivita WHERE azione = ?', [AvvisoAmministratori::NUOVO]));
    }

    public function testPromemoriaDopo182GiorniENonDopo100(): void
    {
        $this->revisioneDi(100);
        $this->assertSame('', $this->contenitore()->get(PromemoriaRevisione::class)->cron());
        $this->assertSame([], $this->mailer->inviate);

        $this->db->esegui('DELETE FROM log_attivita');
        $this->revisioneDi(182);
        $this->contenitore()->get(PromemoriaRevisione::class)->cron();
        $this->assertEqualsCanonicalizing(['anna@unical.it', 'vera@unical.it'], array_column($this->mailer->inviate, 'a'));

        // non più di una ogni 7 giorni
        $this->assertSame('', $this->contenitore('2026-12-05 10:00:00')->get(PromemoriaRevisione::class)->cron());
        $this->assertCount(2, $this->mailer->inviate);
        $this->contenitore('2026-12-06 10:00:00')->get(PromemoriaRevisione::class)->cron();
        $this->assertCount(4, $this->mailer->inviate);
    }

    public function testSenzaNessunaRevisioneIlPrimoGiroSegnaSoloLInizioDelConteggio(): void
    {
        $this->assertStringContainsString('inizio del conteggio', $this->contenitore()->get(PromemoriaRevisione::class)->cron());
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM log_attivita WHERE azione = ?', [ImpostazioniSistemaRepository::AZIONE_INIZIO_CONTEGGIO]));
        $this->assertNull((new ImpostazioniSistemaRepository($this->db))->revisionePermessiIl());
        // 100 giorni dopo ancora niente, e la riga resta una sola
        $this->assertSame('', $this->contenitore('2027-03-09 10:00:00')->get(PromemoriaRevisione::class)->cron());
        $this->assertSame([], $this->mailer->inviate);

        // 182 giorni dopo l'inizio
        $this->contenitore('2027-05-30 11:00:00')->get(PromemoriaRevisione::class)->cron();
        $this->assertCount(2, $this->mailer->inviate);
        $this->assertStringContainsString('mai', $this->mailer->inviate[0]['corpo']);
    }

    private function revisioneDi(int $giorniFa): void
    {
        $this->db->esegui('INSERT INTO log_attivita (utente_id, azione, data_ora) VALUES (1, ?, ?)',
            [ImpostazioniSistemaRepository::AZIONE_REVISIONE, date('Y-m-d H:i:s', (int) strtotime(self::ADESSO . " -$giorniFa days"))]);
    }
}
