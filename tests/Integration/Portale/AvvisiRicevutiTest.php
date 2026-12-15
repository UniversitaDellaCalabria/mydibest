<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Assistenza\Push\ChiaviVapid;
use App\Assistenza\Push\CurvaEc;
use App\Assistenza\Push\InvioPush;
use App\Assistenza\Push\ServizioPush;
use App\Assistenza\Push\SottoscrizioniRepository;
use App\Auth\Csrf;
use App\Auth\UtenteRepository;
use App\Core\Ambiente;
use App\Core\App;
use App\Core\Config;
use App\Core\Sito;
use App\Email\InvioEmail;
use App\Email\ModelliEmail;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\AvvisiRicevuti;
use App\Portale\Instradamento\Rotte;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Portale\NotificaDopoEmail;
use App\Portale\Pagine\PaginaAppNotifiche;
use App\Portale\Pagine\PaginaNotifiche;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\ServizioPushFinto;
use Tests\Integration\DatabaseDiProva;

// XAMPP non trova openssl.cnf da solo: va detto prima che OpenSSL si carichi
if (!getenv('OPENSSL_CONF') && DIRECTORY_SEPARATOR === '\\' && is_file('C:/xampp/php/extras/ssl/openssl.cnf')) {
    putenv('OPENSSL_CONF=C:/xampp/php/extras/ssl/openssl.cnf');
}

/**
 * C2, con MariaDB: l'elenco «Notifiche» dell'app. Chi lo scrive (ServizioPush::avvisaPersona, l'email che diventa notifica, la risposta dell'assistenza),
 * anche senza telefoni iscritti; la pulizia dopo 90 giorni; l'API GET e POST, ognuno solo le sue. Persone: 7 ha un telefono, 8 non ne ha.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class AvvisiRicevutiTest extends DatabaseDiProva
{
    private const RADICE = 'https://portale.test/mydibest';

    private ServizioPush $push;
    private ServizioPushFinto $http;
    private AvvisiRicevuti $avvisi;
    private OrologioFisso $orologio;
    private ChiaviVapid $vapid;
    private AuthSessioneInMemoria $sessione;

    protected function tabelle(): array
    {
        return [
            'push_sottoscrizioni' => self::tabellaVera('push_sottoscrizioni'),
            'push_preferenze' => self::tabellaVera('push_preferenze'),
            'avvisi_ricevuti' => self::tabellaVera('avvisi_ricevuti'),
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, email VARCHAR(150), email_personalizzata TINYINT(1) NOT NULL DEFAULT 0, email_verificata_il DATETIME DEFAULT NULL)',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui("INSERT INTO utenti (id, email) VALUES (7, 'maria.verdi@unical.it'), (8, 'senza.telefono@unical.it')");
        $this->orologio = new OrologioFisso('2026-12-14 10:00:00');
        $this->avvisi = new AvvisiRicevuti($this->db, $this->orologio);
        $k = CurvaEc::genera();
        $this->vapid = new ChiaviVapid(new Config(['PUSH_VAPID_PUBLIC' => CurvaEc::b64uCodifica($k['pubblica']), 'PUSH_VAPID_PRIVATE' => CurvaEc::b64uCodifica($k['privata'])]), $this->orologio);
        $this->http = new ServizioPushFinto();
        $this->push = $this->servizio($this->vapid);
        self::assertNull($this->push->iscriviPersona(7, $this->http->dispositivo('telefono'), 'Chrome'));
        $this->sessione = new AuthSessioneInMemoria();
    }

    private function servizio(ChiaviVapid $vapid): ServizioPush
    {
        return new ServizioPush(new InvioPush($vapid, $this->http, new Ambiente(false)), new SottoscrizioniRepository($this->db), $vapid, $this->orologio, $this->avvisi);
    }

    /** @return list<array<string, mixed>> */
    private function righe(): array
    {
        return $this->db->righe('SELECT * FROM avvisi_ricevuti ORDER BY id');
    }

    public function testUnAvvisoRestaNellElencoAncheSenzaTelefonoEIlTelefonoNeRiceveIlNumero(): void
    {
        self::assertSame(1, $this->push->avvisaPersona(7, 'Da firmare', 'Hai un documento', self::RADICE . '/da_fare.php', 'da-fare'));
        self::assertSame(0, $this->push->avvisaPersona(8, 'SOS aula 5C2', 'Serve aiuto', self::RADICE . '/sos_interventi.php?id=3', 'sos-3', categoria: 'sos'));

        [$a, $b] = $this->righe();
        self::assertSame([7, 'da_fare', 'Da firmare', 'Hai un documento', 'da-fare', '2026-12-14 10:00:00', null], [(int) $a['utente_id'], $a['categoria'], $a['titolo'], $a['testo'], $a['tag'], $a['creato_il'], $a['letto_il']]);
        self::assertSame([8, 'sos'], [(int) $b['utente_id'], $b['categoria']]);
        self::assertSame((string) $a['id'], $this->http->notifiche()[0]['avviso'], 'il telefono sa quale avviso segnare letto');
    }

    public function testComeSulTelefonoUnAvvisoNonLettoConLoStessoTagVieneSostituito(): void
    {
        $this->push->avvisaPersona(8, 'Hai una cosa in scadenza', 'Apri', self::RADICE . '/area_personale.php', 'da-fare');
        $this->push->avvisaPersona(8, 'Hai due cose in scadenza', 'Apri', self::RADICE . '/area_personale.php', 'da-fare');

        self::assertCount(1, $this->righe());
        self::assertSame('Hai due cose in scadenza', $this->righe()[0]['titolo']);

        $this->avvisi->segnaTutti(8);
        $this->push->avvisaPersona(8, 'Hai tre cose in scadenza', 'Apri', self::RADICE . '/area_personale.php', 'da-fare');
        self::assertCount(2, $this->righe(), 'uno già letto non si tocca');
        self::assertSame(1, $this->avvisi->nonLetti(8));
    }

    public function testUnaCategoriaSpentaNonEntraNellElenco(): void
    {
        $this->db->esegui("INSERT INTO push_preferenze (utente_id, categoria, attiva) VALUES (8, 'eventi', 0)");
        $this->push->avvisaPersona(8, 'Evento', 'Novità', self::RADICE . '/x.php', 'a', categoria: 'eventi');

        self::assertSame([], $this->righe());
    }

    public function testLEmailAChiHaUnAccountEntraNellElencoAncheSenzaTelefonoESenzaChiaviDelServer(): void
    {
        $senzaChiavi = $this->servizio(new ChiaviVapid(new Config([]), $this->orologio));
        self::assertFalse($senzaChiavi->attivo());
        $punto = new NotificaDopoEmail($senzaChiavi, new UtenteRepository($this->db), new Sito(dirname(__DIR__, 3), self::RADICE));
        $invio = new InvioEmail(new MailerFinto(), new ModelliEmail($this->db), $punto);

        self::assertTrue($invio->invia('senza.telefono@unical.it', 'evento_approvata', ['nome' => 'Maria', 'evento' => 'Notte dei ricercatori', 'turno' => ''], self::RADICE . '/ricevuta.php?c=1'));
        self::assertTrue($invio->invia('senza.telefono@unical.it', 'profilo_codice_email', []));

        [$a] = $this->righe();
        self::assertCount(1, $this->righe(), 'le email escluse non entrano');
        self::assertSame([8, 'eventi', 'Novità su un tuo evento: tocca per aprire.', self::RADICE . '/ricevuta.php?c=1'], [(int) $a['utente_id'], $a['categoria'], $a['testo'], $a['link']]);
    }

    public function testLaRispostaDellAssistenzaEntraNellElencoDiChiHaUnAccount(): void
    {
        $this->push->avvisaUtente(['id' => '4', 'utente_id' => '8'], self::RADICE . '/assistenza.php?c=4');
        $this->push->avvisaUtente(['id' => '5', 'utente_id' => null], self::RADICE . '/assistenza.php?c=5');

        self::assertCount(1, $this->righe());
        self::assertSame(['assistenza', 'Assistenza MyDiBEST'], [$this->righe()[0]['categoria'], $this->righe()[0]['titolo']]);
    }

    public function testDopoNovantaGiorniSiCancella(): void
    {
        $this->push->avvisaPersona(8, 'Vecchio', '', '', 'a');
        $this->push->avvisaPersona(8, 'Ancora buono', '', '', 'b');
        $this->db->esegui("UPDATE avvisi_ricevuti SET creato_il = IF(titolo = 'Vecchio', '2026-09-14 09:00:00', '2026-09-16 09:00:00')");

        self::assertSame(1, $this->avvisi->pulisci());
        self::assertSame(['Ancora buono'], array_column($this->righe(), 'titolo'));
    }

    // ───────────────────────────── API ─────────────────────────────

    private function chiedi(?int $utente, string $metodo = 'GET', array $post = []): Risposta
    {
        unset($this->sessione->dati['utente_id']);
        if ($utente !== null) {
            $this->sessione->dati['utente_id'] = $utente;
        }
        $pagina = new PaginaAppNotifiche($this->sessione, new UtenteRepository($this->db), $this->avvisi, new Sito(dirname(__DIR__, 3), self::RADICE));

        return $pagina(Richiesta::finta($metodo, '/mydibest/api/app/v1/notifiche', [], $post));
    }

    /** @return array<string, mixed> */
    private static function dati(Risposta $r): array
    {
        return json_decode($r->corpo(), true, 8, JSON_THROW_ON_ERROR);
    }

    public function testLElencoEDellaPersonaDalPiuNuovoConILinkRelativi(): void
    {
        $this->db->esegui("INSERT INTO avvisi_ricevuti (utente_id, categoria, titolo, testo, link, creato_il, letto_il) VALUES
            (7, 'eventi', 'Primo', 't1', ?, '2026-12-10 08:00:00', '2026-12-11 08:00:00'),
            (7, 'sos', 'Secondo', 't2', 'https://altrove.example.org/x', '2026-12-13 08:00:00', NULL),
            (8, 'eventi', 'Di un altro', 't3', '', '2026-12-13 09:00:00', NULL)", [self::RADICE . '/miei_eventi.php#prenotazione-3']);

        $d = self::dati($this->chiedi(7));

        self::assertSame(['Secondo', 'Primo'], array_column($d['avvisi'], 'titolo'));
        self::assertSame(1, $d['non_lette']);
        self::assertSame([false, true], array_column($d['avvisi'], 'letta'));
        self::assertSame(['https://altrove.example.org/x', 'miei_eventi.php#prenotazione-3'], array_column($d['avvisi'], 'link'));
        self::assertSame(strtotime('2026-12-13 08:00:00'), $d['avvisi'][0]['quando']);
    }

    public function testSiSegnanoSoloLeProprie(): void
    {
        $this->push->avvisaPersona(8, 'Uno', '', '', 'a');
        $this->push->avvisaPersona(8, 'Due', '', '', 'b');
        $this->push->avvisaPersona(7, 'Di Maria', '', '', 'c');
        [$uno, $due, $altrui] = array_map(static fn (array $r): int => (int) $r['id'], $this->righe());

        self::assertSame(404, $this->chiedi(8, 'POST', ['azione' => 'letta', 'id' => (string) $altrui])->codice());
        self::assertSame(1, $this->avvisi->nonLetti(7));

        self::assertSame(['ok' => true, 'non_lette' => 1], self::dati($this->chiedi(8, 'POST', ['azione' => 'letta', 'id' => (string) $uno])));
        self::assertSame(200, $this->chiedi(8, 'POST', ['azione' => 'letta', 'id' => (string) $uno])->codice(), 'segnarla due volte non è un errore');

        self::assertSame(['ok' => true, 'non_lette' => 0], self::dati($this->chiedi(8, 'POST', ['azione' => 'tutte'])));
        self::assertSame(1, $this->avvisi->nonLetti(7), '«tutte» sono le proprie');
        self::assertNotNull($this->db->valore('SELECT letto_il FROM avvisi_ricevuti WHERE id = ?', [$due]));
    }

    public function testSenzaAccessoMetodoOAzioneSbagliati(): void
    {
        self::assertSame(401, $this->chiedi(null)->codice());
        self::assertSame(401, $this->chiedi(999)->codice(), 'un account cancellato non è collegato');
        self::assertSame(401, $this->chiedi(null, 'POST', ['azione' => 'tutte'])->codice());
        self::assertSame(405, $this->chiedi(7, 'DELETE')->codice());
        self::assertSame(400, $this->chiedi(7, 'POST', ['azione' => 'cancella'])->codice());
    }

    public function testLaPaginaDelSitoSegnaLettoEPortaDoveDiceLAvvisoMaSoloISuoi(): void
    {
        $this->push->avvisaPersona(8, 'SOS aula 5C2', 'Serve aiuto', self::RADICE . '/sos_interventi.php?id=3', 'sos-3', categoria: 'sos');
        $this->push->avvisaPersona(8, 'Senza link', '', '', 'b');
        $this->push->avvisaPersona(7, 'Di Maria', '', self::RADICE . '/profilo.php', 'c');
        [$sos, $senza, $altrui] = array_map(static fn (array $r): int => (int) $r['id'], $this->righe());
        $sito = function (?int $utente, array $post): ?string {
            $this->sessione->dati = $utente === null ? [] : ['utente_id' => $utente];
            $pagina = new PaginaNotifiche($this->sessione, new UtenteRepository($this->db), $this->avvisi, new Csrf($this->sessione), $this->orologio, App::per(self::$conn)->get(SincronizzaAccesso::class));

            return $pagina(Richiesta::finta('POST', '/mydibest/notifiche.php', [], $post))->intestazione('Location');
        };

        self::assertSame('saml_login.php?redirect=notifiche.php', $sito(null, ['id' => (string) $sos]));
        self::assertSame('notifiche.php', $sito(8, ['id' => (string) $altrui]), 'l\'avviso di un altro non si apre');
        self::assertSame(1, $this->avvisi->nonLetti(7));
        self::assertSame(self::RADICE . '/sos_interventi.php?id=3', $sito(8, ['id' => (string) $sos]));
        self::assertSame(1, $this->avvisi->nonLetti(8));
        self::assertSame('notifiche.php', $sito(8, ['id' => (string) $senza]));
        self::assertSame(0, $this->avvisi->nonLetti(8));
        self::assertSame('notifiche.php', $sito(7, ['azione' => 'tutte']));
        self::assertSame(0, $this->avvisi->nonLetti(7));
    }

    public function testLaRottaChiedeIlTokenNeiPost(): void
    {
        $rotte = array_filter(Rotte::elenco(), static fn (object $r): bool => $r->pagina === PaginaAppNotifiche::class);

        self::assertCount(1, $rotte);
        self::assertNull(array_values($rotte)[0]->senzaCsrf);
    }
}
