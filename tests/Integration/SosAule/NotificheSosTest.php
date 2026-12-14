<?php

declare(strict_types=1);

namespace Tests\Integration\SosAule;

use App\Assistenza\Push\ChiaviVapid;
use App\Assistenza\Push\CurvaEc;
use App\Assistenza\Push\InvioPush;
use App\Assistenza\Push\ServizioPush;
use App\Core\Ambiente;
use App\Core\Config;
use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Infrastructure\Mail\Mailer;
use App\SosAule\AuleRepository;
use App\SosAule\NotificheSos;
use App\SosAule\PersoneSos;
use App\SosAule\ServizioSos;
use App\SosAule\VociDiPartenza;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\ServizioPushFinto;
use Tests\Integration\DatabaseDiProva;

// Windows (XAMPP): OpenSSL non trova openssl.cnf da solo e non crea le chiavi P-256. La variabile si legge all'avvio di PHP, per questo la classe
// gira in processi figli (che la ereditano), come RecapitiPushTest.
if (!getenv('OPENSSL_CONF') && DIRECTORY_SEPARATOR === '\\' && is_file('C:/xampp/php/extras/ssl/openssl.cnf')) {
    putenv('OPENSSL_CONF=C:/xampp/php/extras/ssl/openssl.cnf');
}

/**
 * S4, con MariaDB: gli avvisi delle segnalazioni, email e notifiche sul telefono.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class NotificheSosTest extends DatabaseDiProva
{
    protected function tabelle(): array
    {
        $t = Definizioni::tabelle();

        return [
            'sos_aule' => $t['sos_aule'],
            'sos_referenti' => $t['sos_referenti'],
            'sos_studenti' => $t['sos_studenti'],
            'sos_tipi' => $t['sos_tipi'],
            'sos_esiti' => $t['sos_esiti'],
            'sos_segnalazioni' => $t['sos_segnalazioni'],
            'sos_cronologia' => $t['sos_cronologia'],
            'push_sottoscrizioni' => self::tabellaVera('push_sottoscrizioni'),
            'personale_ateneo' => $t['personale_ateneo'],
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100), email VARCHAR(255), ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(255) NOT NULL DEFAULT \'\', persona_id VARCHAR(80) NULL)',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
            'impostazioni_sistema' => 'CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY)',
        ];
    }

    protected function setUp(): void
    {
        if (self::$conn !== null) {
            self::$conn->query('DROP TABLE IF EXISTS `sos_cronologia`'); // punta a sos_segnalazioni (chiave esterna): va tolta per prima
        }
        parent::setUp();
        $this->allineaColonne();
        VociDiPartenza::inserisci($this->db);
        $this->db->esegui('INSERT INTO impostazioni_sistema (id, sos_aperto) VALUES (1, 1)');
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (6, 'Docenti')");
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruoli_secondari) VALUES (3, 'Maria', 'Docente', 'maria.docente@unical.it', '6')");
    }

    public function testAnnullataAvvisaChiLHaPresaENonChiHaAnnullato(): void
    {
        $mailer = new MailerFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-28 10:14:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/mydibest'));
        $c->istanza(Mailer::class, $mailer);
        \App\Assistenza\Registrazione::registra($c);

        $aula = $c->get(AuleRepository::class)->aggiungi(['nome' => '5C2'], 1);
        foreach ([['P-1', 'chi.prende@unical.it'], ['P-2', 'altro.referente@unical.it']] as [$persona, $email]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$persona, 'Nome', $persona, $email]);
            self::assertTrue($c->get(PersoneSos::class)->aggiungiReferente('aula', $aula, $persona, 1)->riuscito);
        }
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (4, 'Anna', 'Rossi', 'chi.prende@unical.it', 'P-1')");
        $tipo = (int) $this->db->valore("SELECT id FROM sos_tipi WHERE nome = 'Proiettore o schermo'");
        $docente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 3');
        $referente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 4');
        $servizio = $c->get(ServizioSos::class);
        $inviata = $servizio->invia($docente, ['aula_id' => $aula, 'tipo_id' => $tipo, 'urgenza' => 'ferma', 'descrizione' => 'Non si accende'], []);
        self::assertTrue($inviata->esito->riuscito, $inviata->esito->messaggio);
        self::assertTrue($servizio->prendi($inviata->id, $referente)->riuscito);
        self::assertTrue($servizio->annulla($inviata->id, $docente)->riuscito);

        $c->get(NotificheSos::class)->annullata($inviata->id, $docente);

        self::assertSame(['chi.prende@unical.it'], array_map(static fn (array $m): string => strtolower($m['a']), $mailer->inviate));
        self::assertStringContainsString('annullata da chi', $mailer->inviate[0]['corpo']);
    }

    public function testLoStudenteCheLaPerdeEAvvisatoEIlReferenteNo(): void
    {
        $mailer = new MailerFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-28 10:14:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/mydibest'));
        $c->istanza(Mailer::class, $mailer);
        \App\Assistenza\Registrazione::registra($c);

        $aula = $c->get(AuleRepository::class)->aggiungi(['nome' => '5C2'], 1);
        $this->db->esegui("INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES ('P-1', 'Anna', 'Rossi', 'referente@unical.it', 1)");
        self::assertTrue($c->get(PersoneSos::class)->aggiungiReferente('aula', $aula, 'P-1', 1)->riuscito);
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (4, 'Anna', 'Rossi', 'referente@unical.it', 'P-1')");
        $this->db->esegui("INSERT INTO sos_studenti (nome, cognome, email, attivo, aggiunto_il) VALUES ('Sara', 'Verdi', 'sara.verdi@studenti.unical.it', 1, '2026-10-01 09:00:00')");
        $tipo = (int) $this->db->valore("SELECT id FROM sos_tipi WHERE nome = 'Proiettore o schermo'");
        $docente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 3');
        $referente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 4');
        $servizio = $c->get(ServizioSos::class);
        $id = $servizio->invia($docente, ['aula_id' => $aula, 'tipo_id' => $tipo, 'urgenza' => 'ferma', 'descrizione' => 'Non si accende'], [])->id;
        $riga = fn (): array => (array) $this->db->riga('SELECT * FROM sos_segnalazioni WHERE id = ?', [$id]);
        $notifiche = $c->get(NotificheSos::class);

        // da «Presa in carico» il referente passa a uno studente: nessuno la perde
        self::assertTrue($servizio->prendi($id, $referente)->riuscito);
        $prima = $riga();
        self::assertTrue($servizio->affida($id, $referente, (int) $this->db->valore('SELECT id FROM sos_studenti'))->riuscito);
        $notifiche->tolta($prima, $referente);
        self::assertSame([], $mailer->inviate);

        $prima = $riga();
        self::assertTrue($servizio->riprendi($id, $referente)->riuscito);
        $notifiche->tolta($prima, $referente);

        self::assertSame(['sara.verdi@studenti.unical.it'], array_map(static fn (array $m): string => strtolower($m['a']), $mailer->inviate));
        self::assertStringContainsString('non è più affidata a te: non serve più che tu vada', html_entity_decode($mailer->inviate[0]['corpo'], ENT_QUOTES));
    }

    public function testLaNuovaArrivaAncheAgliStudentiEIlCiPensoIoDiUnoStudenteAvvisaGliAltri(): void
    {
        $mailer = new MailerFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-28 10:14:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/mydibest'));
        $c->istanza(Mailer::class, $mailer);
        \App\Assistenza\Registrazione::registra($c);

        $persone = $c->get(PersoneSos::class);
        $aula = $c->get(AuleRepository::class)->aggiungi(['nome' => '5C2'], 1);
        $this->db->esegui("INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES ('P-1', 'Anna', 'Rossi', 'referente@unical.it', 1)");
        self::assertTrue($persone->aggiungiReferente('aula', $aula, 'P-1', 1)->riuscito);
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (4, 'Anna', 'Rossi', 'referente@unical.it', 'P-1')");
        foreach ([[20, 'Sara', 'Verdi', '123456'], [21, 'Luca', 'Neri', '654321']] as [$uid, $nome, $cognome, $matricola]) {
            $email = strtolower($nome . '.' . $cognome) . '@studenti.unical.it';
            $this->db->esegui('INSERT INTO utenti (id, nome, cognome, email, matricola_studente) VALUES (?, ?, ?, ?, ?)', [$uid, $nome, $cognome, $email, $matricola]);
            self::assertTrue($persone->aggiungiStudente(['nome' => $nome, 'cognome' => $cognome, 'email' => $email, 'matricola' => $matricola], 1)->riuscito);
        }
        // uno studente spento non riceve niente
        $this->db->esegui("INSERT INTO sos_studenti (nome, cognome, email, attivo, aggiunto_il) VALUES ('Spento', 'Bianchi', 'spento@studenti.unical.it', 0, '2026-10-01 09:00:00')");
        $tipo = (int) $this->db->valore("SELECT id FROM sos_tipi WHERE nome = 'Proiettore o schermo'");
        $docente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 3');
        $sara = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 20');
        $luca = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 21');
        $servizio = $c->get(ServizioSos::class);
        $id = $servizio->invia($docente, ['aula_id' => $aula, 'tipo_id' => $tipo, 'urgenza' => 'ferma', 'descrizione' => 'Non si accende'], [])->id;
        $notifiche = $c->get(NotificheSos::class);
        $a = static fn (array $mail): array => array_map(static fn (array $m): string => strtolower($m['a']), $mail);

        $notifiche->nuova($id);
        $nuove = $a($mailer->inviate);
        sort($nuove);
        self::assertSame(['luca.neri@studenti.unical.it', 'referente@unical.it', 'sara.verdi@studenti.unical.it'], $nuove);
        self::assertStringContainsString('Ci penso io', html_entity_decode($mailer->inviate[0]['corpo'], ENT_QUOTES));
        // lo studente la vede tra le cose da fare, anche se l'aula non è «sua»
        self::assertContains($id, array_map('intval', array_column($c->get(\App\SosAule\CodaInterventi::class)->schede($sara)['da_fare'], 'id')));

        $esito = $servizio->ciPensoIoStudente($id, $luca);
        self::assertTrue($esito->riuscito, $esito->messaggio);
        $riga = (array) $this->db->riga('SELECT * FROM sos_segnalazioni WHERE id = ?', [$id]);
        self::assertSame('in_corso', $riga['stato']);
        self::assertSame((int) $this->db->valore("SELECT id FROM sos_studenti WHERE matricola = '654321'"), (int) $riga['assegnata_a_studente']);
        // Sara arriva dopo: le si dice chi ci sta già andando
        $tardi = $servizio->ciPensoIoStudente($id, $sara);
        self::assertFalse($tardi->riuscito);
        self::assertStringContainsString('Luca Neri', $tardi->messaggio);
        // da qui Luca è lo studente dell'intervento: può chiuderlo
        self::assertSame(['studente'], $servizio->ruoli($luca, $riga));

        $prima = count($mailer->inviate);
        $notifiche->presa($id, $luca);
        $presa = array_slice($mailer->inviate, $prima);
        $destinatari = $a($presa);
        sort($destinatari);
        self::assertSame(['referente@unical.it', 'sara.verdi@studenti.unical.it'], $destinatari, 'tutti tranne chi l\'ha presa');
        self::assertSame('SOS aula 5C2 — ci pensa Luca Neri (' . $riga['codice'] . ')', $presa[0]['oggetto']);
        self::assertTrue($servizio->risolta($id, $luca)->riuscito);
    }

    public function testStudenteSenzaEmailMaConLaMatricolaRiceveAllEmailDelSuoAccount(): void
    {
        $mailer = new MailerFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-28 10:14:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/mydibest'));
        $c->istanza(Mailer::class, $mailer);
        \App\Assistenza\Registrazione::registra($c);

        $aula = $c->get(AuleRepository::class)->aggiungi(['nome' => '5C2'], 1);
        $this->db->esegui("INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES ('P-1', 'Anna', 'Rossi', 'referente@unical.it', 1)");
        self::assertTrue($c->get(PersoneSos::class)->aggiungiReferente('aula', $aula, 'P-1', 1)->riuscito);
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (4, 'Anna', 'Rossi', 'referente@unical.it', 'P-1')");
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, matricola_studente) VALUES (20, 'Sara', 'Verdi', 'sara.verdi@studenti.unical.it', '123456')");
        self::assertTrue($c->get(PersoneSos::class)->aggiungiStudente(['nome' => 'Sara', 'cognome' => 'Verdi', 'matricola' => '123456'], 1)->riuscito);
        $tipo = (int) $this->db->valore("SELECT id FROM sos_tipi WHERE nome = 'Proiettore o schermo'");
        $docente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 3');
        $referente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 4');
        $servizio = $c->get(ServizioSos::class);
        $id = $servizio->invia($docente, ['aula_id' => $aula, 'tipo_id' => $tipo, 'urgenza' => 'ferma', 'descrizione' => 'Non si accende'], [])->id;
        self::assertTrue($servizio->affida($id, $referente, (int) $this->db->valore('SELECT id FROM sos_studenti'))->riuscito);

        $c->get(NotificheSos::class)->affidata($id, $referente);

        self::assertSame(['sara.verdi@studenti.unical.it'], array_map(static fn (array $m): string => strtolower($m['a']), $mailer->inviate));
    }

    public function testLeNotificheSonoUrgentiConUnTagPerSegnalazione(): void
    {
        $push = new ServizioPushFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $orologio = new OrologioFisso('2026-11-28 10:14:00');
        $c->istanza(Orologio::class, $orologio);
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/mydibest'));
        $c->istanza(Mailer::class, new MailerFinto());
        \App\Assistenza\Registrazione::registra($c);
        $k = CurvaEc::genera();
        $vapid = new ChiaviVapid(new Config(['PUSH_VAPID_PUBLIC' => CurvaEc::b64uCodifica($k['pubblica']), 'PUSH_VAPID_PRIVATE' => CurvaEc::b64uCodifica($k['privata'])]), $orologio);
        $c->istanza(ChiaviVapid::class, $vapid);
        $c->istanza(InvioPush::class, new InvioPush($vapid, $push, new Ambiente(false)));

        $aula = $c->get(AuleRepository::class)->aggiungi(['nome' => '5C2'], 1);
        $this->db->esegui("INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES ('P-1', 'Anna', 'Rossi', 'referente@unical.it', 1)");
        self::assertTrue($c->get(PersoneSos::class)->aggiungiReferente('aula', $aula, 'P-1', 1)->riuscito);
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (4, 'Anna', 'Rossi', 'referente@unical.it', 'P-1')");
        self::assertNull($c->get(ServizioPush::class)->iscriviPersona(4, $push->dispositivo('referente'), 'Chrome'));
        self::assertNull($c->get(ServizioPush::class)->iscriviPersona(3, $push->dispositivo('docente'), 'Chrome'));
        $tipo = (int) $this->db->valore("SELECT id FROM sos_tipi WHERE nome = 'Proiettore o schermo'");
        $docente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 3');
        $referente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 4');
        $servizio = $c->get(ServizioSos::class);
        $dati = ['aula_id' => $aula, 'tipo_id' => $tipo, 'urgenza' => 'ferma', 'descrizione' => 'Non si accende'];
        $primo = $servizio->invia($docente, $dati, [])->id;
        $secondo = $servizio->invia($docente, $dati, [])->id;
        self::assertGreaterThan($primo, $secondo);
        $notifiche = $c->get(NotificheSos::class);

        $notifiche->nuova($primo);
        $notifiche->nuova($secondo);
        $notifiche->staArrivando($primo, $referente);

        $partite = $push->notifiche();
        self::assertSame(['sos-' . $primo, 'sos-' . $secondo, 'sos-' . $primo], array_column($partite, 'tag'), 'due SOS = due tag; «sta arrivando» sostituisce la sua');
        self::assertSame(['high', 'high', 'high'], array_column($partite, 'urgenza'));
        self::assertSame([900, 900, 900], array_column($partite, 'ttl'));
        self::assertStringContainsString('referente-', $partite[0]['endpoint']);
        self::assertStringContainsString('docente-', $partite[2]['endpoint']);
        self::assertStringContainsString('sta arrivando', $partite[2]['corpo']);
    }

    public function testSenzaReferentiVaAllaRiservaUnaEmailPerPersona(): void
    {
        $mailer = new MailerFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-28 10:14:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/mydibest'));
        $c->istanza(Mailer::class, $mailer);
        \App\Assistenza\Registrazione::registra($c);

        $aula = $c->get(AuleRepository::class)->aggiungi(['nome' => '5C2'], 1);
        // la stessa persona compare due volte (due schede dell'anagrafe con lo stesso indirizzo): deve ricevere una email sola
        foreach ([['P-1', 'coordinatore@unical.it'], ['P-2', 'secondo@unical.it'], ['P-3', 'Coordinatore@unical.it']] as [$persona, $email]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$persona, 'Nome', $persona, $email]);
            self::assertTrue($c->get(PersoneSos::class)->aggiungiReferente('riserva', null, $persona, 1)->riuscito);
        }
        $tipo = (int) $this->db->valore("SELECT id FROM sos_tipi WHERE nome = 'Proiettore o schermo'");
        $utente = (array) $this->db->riga('SELECT * FROM utenti WHERE id = 3');
        $esito = $c->get(ServizioSos::class)->invia($utente, ['aula_id' => $aula, 'tipo_id' => $tipo, 'urgenza' => 'ferma', 'descrizione' => 'Non si accende'], []);
        self::assertTrue($esito->esito->riuscito, $esito->esito->messaggio);

        $c->get(NotificheSos::class)->nuova($esito->id);

        $a = array_map(static fn (array $m): string => strtolower($m['a']), $mailer->inviate);
        sort($a);
        self::assertSame(['coordinatore@unical.it', 'secondo@unical.it'], $a);
        self::assertSame('SOS aula 5C2 — La lezione è ferma — Proiettore o schermo', $mailer->inviate[0]['oggetto']);
        self::assertStringContainsString('sos_interventi.php?id=' . $esito->id, $mailer->inviate[0]['corpo']);
        self::assertStringContainsString('Non si accende', $mailer->inviate[0]['corpo']);
    }
}
