<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\LimiteRichieste;
use App\Auth\UtenteRepository;
use App\Core\App;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Sito;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Iscrizioni\AccessoPrenotazione;
use App\Iscrizioni\PrenotazioneRepository;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Portale\Pagine\PaginaAppEventi;
use App\Portale\Pagine\PaginaStampaRicevuta;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\Iscrizioni\IscrizioniBase;

/**
 * GET api/app/v1/eventi, con MariaDB: solo le iscrizioni della persona, i prossimi e i passati degli ultimi 12 mesi, il QR uguale a quello della
 * ricevuta, l'attestato solo quando c'è. Oggi è il 13/12/2026.
 */
final class PaginaAppEventiTest extends IscrizioniBase
{
    private const DOCENTE = 7;
    private const ALTRO = 9;

    protected function setUp(): void
    {
        parent::setUp();
        // una alla volta: qualcuna c'è già (allineaColonne), e un ALTER unico fallirebbe tutto insieme
        foreach (["ruolo_id INT DEFAULT 5", "ruoli_secondari VARCHAR(100) DEFAULT ''", 'email_personalizzata TINYINT DEFAULT 0', 'email_verificata_il DATETIME NULL',
            "matricola VARCHAR(50) DEFAULT ''", "matricola_studente VARCHAR(50) DEFAULT ''", "matricola_dipendente VARCHAR(50) DEFAULT ''"] as $colonna) {
            self::$conn->query("ALTER TABLE utenti ADD COLUMN $colonna");
        }
        $this->c->istanza(Orologio::class, new OrologioFisso('2026-12-13 10:00:00'));
        $this->c->istanza(IndirizzoClient::class, new ClientFinto());
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email) VALUES (?, 'Mario', 'Bianchi', 'mario.bianchi@unical.it'), (?, 'Ada', 'Verdi', 'ada@unical.it')", [self::DOCENTE, self::ALTRO]);
        $this->db->esegui('INSERT INTO configurazione_portale (id) VALUES (1)');
    }

    private function chiedi(?int $utente, string $metodo = 'GET'): Risposta
    {
        unset($this->sessione->dati['utente_id']);
        if ($utente !== null) {
            $this->sessione->scrivi('utente_id', $utente);
        }

        return ($this->c->get(PaginaAppEventi::class))(Richiesta::finta($metodo, '/mydibest/api/app/v1/eventi'));
    }

    /** @return array<string, mixed> */
    private function eventi(int $utente = self::DOCENTE): array
    {
        $r = $this->chiedi($utente);
        self::assertSame(200, $r->codice());

        return json_decode($r->corpo(), true, 16, JSON_THROW_ON_ERROR);
    }

    /** Un evento con un turno in quel giorno e la prenotazione della persona. @param array<string, mixed> $campi @param array<string, mixed> $evento */
    private function iscritto(int $eventoId, ?string $giorno, string $stato = 'confermata', array $campi = [], array $evento = []): int
    {
        [$turno] = $this->evento($eventoId, [['data_turno' => $giorno, 'nome_turno' => 'Gruppo A']], $evento);

        return $this->pren($turno, $stato, $campi + ['utente_id' => self::DOCENTE, 'email' => 'mario.bianchi@unical.it']);
    }

    public function testSenzaAccesso401ESoloLettura(): void
    {
        $r = $this->chiedi(null);
        self::assertSame(401, $r->codice());
        self::assertSame(['ok' => false, 'errore' => 'Non sei collegato.'], json_decode($r->corpo(), true));
        self::assertSame(401, $this->chiedi(999)->codice(), 'un account cancellato non è più collegato');
        self::assertSame(405, $this->chiedi(self::DOCENTE, 'POST')->codice());
    }

    public function testSoloLeProprieIscrizioniProssimeEPassateDellUltimoAnno(): void
    {
        $this->iscritto(10, '2027-01-20');
        $presto = $this->iscritto(11, '2026-12-20');
        $this->iscritto(12, '2027-02-01', 'in_attesa');
        $this->iscritto(13, '2027-03-01', 'annullata');
        $this->iscritto(14, '2027-03-02', 'rifiutata');
        $this->iscritto(15, '2026-06-01');
        $this->iscritto(16, '2025-12-13');
        $this->iscritto(17, '2025-12-12'); // più di dodici mesi fa
        [$altrui] = $this->evento(18, [['data_turno' => '2026-12-21']]);
        $this->pren($altrui, 'confermata', ['utente_id' => self::ALTRO, 'email' => 'ada@unical.it']);

        $d = $this->eventi();

        self::assertSame(['Evento 11', 'Evento 10', 'Evento 12'], array_column($d['prossimi'], 'titolo'), 'dal più vicino; niente annullate, rifiutate o di altri');
        self::assertSame(['Evento 15', 'Evento 16'], array_column($d['passati'], 'titolo'), 'dal più recente, ultimi 12 mesi');
        $e = $d['prossimi'][0];
        self::assertSame(['OpenLab', 'Gruppo A', 'Aula', '20/12/2026 · 10:00–12:00', 'Confermata', true, false], [$e['area'], $e['turno'], $e['luogo'], $e['quando'], $e['stato'], $e['confermata'], $e['presente']]);
        self::assertSame('miei_eventi.php#prenotazione-' . $presto, $e['link']);
        self::assertSame(strtotime('2026-12-20 12:00:00'), $e['scade']);
        self::assertSame('Lista d\'Attesa', $d['prossimi'][2]['stato']);
        self::assertSame('miei_eventi.php', $d['passati'][0]['link']);
        self::assertSame('agenda.php', $d['link_prenota']);
    }

    public function testIlQrEQuelloDellaRicevutaESoloPerChiEConfermato(): void
    {
        $confermata = $this->iscritto(10, '2026-12-20');
        $this->iscritto(11, '2026-12-21', 'in_attesa');
        $this->iscritto(12, '2026-06-01');

        $d = $this->eventi();

        // la ricevuta montata come nella sua prova (PaginaStampaRicevutaTest), sugli stessi dati e con lo stesso indirizzo del portale
        App::avvia(self::$conn);
        $pagina = new PaginaStampaRicevuta(App::get(PrenotazioneRepository::class), App::get(LimiteRichieste::class), $this->sessione, new ClientFinto(),
            $this->c->get(Sito::class), App::get(SincronizzaAccesso::class), App::get(UtenteRepository::class), App::get(AccessoPrenotazione::class));
        $ricevuta = $pagina(Richiesta::finta('GET', '/stampa_ricevuta.php', ['id' => $confermata]))->corpo();
        self::assertSame(1, preg_match('/data-qr="([^"]+)"/', $ricevuta, $m), 'la ricevuta ha il suo QR');
        self::assertSame(html_entity_decode($m[1], ENT_QUOTES), $d['prossimi'][0]['qr']);
        self::assertSame('http://prova.it/eventi/checkin.php?code=PR-1', $d['prossimi'][0]['qr']);
        self::assertNull($d['prossimi'][1]['qr'], 'in lista d\'attesa il check-in non accetta');
        self::assertNull($d['passati'][0]['qr']);
    }

    public function testUnEventoSenzaPrenotazioneNonHaBiglietto(): void
    {
        $this->iscritto(10, '2026-12-20', 'confermata', ['presente' => 1], ['richiede_prenotazione' => 0]);

        $e = $this->eventi()['prossimi'][0];

        self::assertSame(['', null, true], [$e['codice'], $e['qr'], $e['presente']]);
    }

    public function testLAttestatoCEsoloQuandoSiPuoScaricare(): void
    {
        $this->iscritto(10, '2026-06-01', 'confermata', ['presente' => 1]);
        $this->iscritto(11, '2026-05-01', 'confermata', ['presente' => 0]);
        $this->iscritto(12, '2026-04-01', 'confermata', ['presente' => 1]);
        $this->db->esegui('UPDATE eventi SET rilascia_attestato = 0 WHERE id = 12');

        $passati = $this->eventi()['passati'];

        self::assertSame(['titolo' => 'Scarica l\'attestato', 'link' => 'stampa_attestato.php?code=PR-1'], $passati[0]['attestato']);
        self::assertNull($passati[1]['attestato'], 'senza check-in');
        self::assertNull($passati[2]['attestato'], 'evento che non rilascia attestati');
    }

    public function testProgettiEClassi(): void
    {
        $this->iscritto(10, '2026-06-01', 'confermata', ['presente' => 1], ['tipo' => 'progetto']);
        $this->iscritto(11, '2026-05-01', 'confermata', ['presente' => 1], ['tipo' => 'progetto']);
        $this->iscritto(12, '2026-04-01', 'confermata', ['attestato_inviato' => 1], ['tipo' => 'progetto']);
        $this->db->esegui("INSERT INTO progetti_dettagli (evento_id, data_fine, per_scuole, attestati) VALUES (10, '2026-07-01', 0, 1), (11, '2999-07-01', 0, 1), (12, '2026-07-01', 1, 1)");

        $d = $this->eventi();
        $tutti = array_column([...$d['prossimi'], ...$d['passati']], null, 'titolo');

        self::assertSame('stampa_attestato.php?code=PR-1', $tutti['Evento 10']['attestato']['link'] ?? null, 'progetto concluso');
        self::assertNull($tutti['Evento 11']['attestato'], 'progetto ancora in corso');
        self::assertSame(['titolo' => 'Attestati degli studenti', 'link' => 'attestati_gruppo.php?code=PR-3'], $tutti['Evento 12']['attestato'], 'classe: quelli inviati');
    }

    public function testDopoLaScadenzaNonSiPuoPiuAnnullare(): void
    {
        $this->iscritto(10, '2026-12-20');
        $this->iscritto(11, '2026-12-21');
        $this->db->esegui("UPDATE turni SET annullabile_fino = '2000-01-01 00:00:00' WHERE evento_id = 11");

        self::assertSame([true, false], array_column($this->eventi()['prossimi'], 'annullabile'));
    }
}
