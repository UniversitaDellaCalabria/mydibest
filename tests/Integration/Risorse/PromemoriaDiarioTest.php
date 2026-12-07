<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\DiarioBordoRepository;
use App\Risorse\ListaAttesaRisorse;
use App\Risorse\NotificheRisorse;
use App\Risorse\PromemoriaPrenotazioni;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioScadenzeRisorsa;
use Tests\Doppi\OrologioFisso;

/**
 * Passo D3: i promemoria del diario di bordo. Il primo parte 2 ore dopo la fine del viaggio, poi uno al giorno finché il viaggio non ha una tratta, al massimo
 * 10; dal terzo la copia va anche a chi gestisce il mezzo (emailGestori: qui Rita, responsabile del Doblò con le notifiche). Il cron gira con l'orologio finto
 * (PromemoriaPrenotazioni con un OrologioFisso per ogni «giorno»). Sopra MezzoBase: il Doblò, qui con il diario acceso e il ritiro spento (così il cron non
 * manda anche le email «da riconsegnare»). Ugo (4) ha prenotato, Maria (7) era l'altra conducente.
 */
final class PromemoriaDiarioTest extends MezzoBase
{
    private const OGGETTO = 'Diario di bordo da compilare: Doblò';
    private const OGGETTO_GESTORI = 'Diario di bordo non compilato: Doblò';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui('UPDATE risorse SET diario_attivo = 1, ritiro_riconsegna = 0 WHERE id = ?', [$this->doblo]);
        $this->db->esegui("INSERT INTO risorse_responsabili (risorsa_id, persona_id, nominativo, email, puo_approvare) VALUES (?, 'P-RITA', 'Rita Referente', 'rita@x.it', 0)", [$this->doblo]);
    }

    /** Il viaggio di Ugo con Maria come altra conducente, finito alle 18:00 del giorno indicato. */
    private function viaggio(string $codice = 'RS-PD1', string $giorno = '2026-12-01'): string
    {
        $this->inserisci(4, "$giorno 08:00:00", "$giorno 18:00:00", $codice);
        $this->db->esegui('UPDATE prenotazioni_risorse SET co_conducenti_json = ? WHERE codice = ?', [json_encode([['nome' => 'Maria Autista', 'email' => 'maria@x.it', 'persona_id' => null]]), $codice]);

        return $codice;
    }

    /** Un giro del cron all'ora indicata. */
    private function cron(string $quando): int
    {
        $c = $this->c;

        return (new PromemoriaPrenotazioni($c->get(RisorsaRepository::class), $c->get(NotificheRisorse::class), $c->get(DiarioBordoRepository::class), $c->get(ServizioScadenzeRisorsa::class),
            $c->get(ListaAttesaRisorse::class), new OrologioFisso($quando)))->inviaPromemoria();
    }

    private function quanteA(string $a, string $oggetto = self::OGGETTO): int
    {
        return count(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a && str_contains($m['oggetto'], $oggetto)));
    }

    /** @return array{0: int, 1: ?string} quanti promemoria e l'ultimo */
    private function conto(string $codice): array
    {
        $p = $this->prenotazioneDi($codice);

        return [(int) $p['diario_promemoria_n'], $p['diario_promemoria_il'] !== null ? (string) $p['diario_promemoria_il'] : null];
    }

    private function trattaScritta(string $codice): void
    {
        $p = $this->prenotazioneDi($codice);
        $this->db->esegui("INSERT INTO risorse_diario_tratte (diario_id, prenotazione_id, risorsa_id, data, conducente, partenza_luogo, arrivo_luogo, km_iniziali, km_finali) VALUES (1, ?, ?, '2026-12-01', 'Ugo Estraneo', 'Rende', 'Cosenza', 100, 130)", [$p['id'], $this->doblo]);
    }

    public function testUnoAlGiornoDalTerzoInCopiaAiResponsabiliEBastaDopoDieci(): void
    {
        $c = $this->viaggio();

        $this->cron('2026-12-01 19:00:00');
        self::assertSame(0, $this->quanteA('ugo@x.it'), 'finito da meno di 2 ore: ancora niente');

        // giorno 1: a chi ha prenotato e all'altra conducente, con il link alla scheda e la conseguenza scritta
        $this->cron('2026-12-01 20:30:00');
        self::assertSame(1, $this->quanteA('ugo@x.it'));
        self::assertSame(1, $this->quanteA('maria@x.it'));
        self::assertSame(0, $this->quanteA('rita@x.it', 'Diario di bordo'), 'i primi due non vanno a chi gestisce');
        $email = $this->mailer->inviate[0];
        self::assertStringContainsString('Finché non lo compili non puoi prenotare di nuovo i mezzi del Dipartimento', $email['corpo']);
        self::assertStringContainsString('prenotazione_mezzo.php?c=RS-PD1', $email['corpo']);
        self::assertStringNotContainsString('in copia', $email['corpo']);
        self::assertSame([1, '2026-12-01 20:30:00'], $this->conto($c));

        $this->cron('2026-12-01 23:30:00');
        self::assertSame(1, $this->quanteA('ugo@x.it'), 'nello stesso giorno non ne parte un altro');

        // giorno 2: il secondo, ancora senza copia
        $this->cron('2026-12-02 07:00:00');
        self::assertSame(2, $this->quanteA('ugo@x.it'));
        self::assertSame(0, $this->quanteA('rita@x.it', 'Diario di bordo'));
        self::assertSame([2, '2026-12-02 07:00:00'], $this->conto($c));

        // giorno 3: il terzo dice che va in copia, e Rita riceve la sua email (una, con il numero dei promemoria)
        $this->mailer->inviate = [];
        $this->cron('2026-12-03 07:00:00');
        self::assertSame(1, $this->quanteA('ugo@x.it'));
        self::assertStringContainsString('arriva in copia anche a chi gestisce il mezzo', $this->mailer->inviate[0]['corpo']);
        self::assertSame(1, $this->quanteA('rita@x.it', self::OGGETTO_GESTORI . ' – Ugo Estraneo'));
        $copia = array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === 'rita@x.it'))[0];
        self::assertStringContainsString('gli abbiamo scritto 3 volte', $copia['corpo']);
        self::assertStringContainsString('prenotazione_mezzo.php?c=RS-PD1', $copia['corpo']);
        self::assertSame(3, $this->conto($c)[0]);

        // dal 4° al 10° giorno: uno al giorno, sempre in copia; poi basta
        for ($g = 4; $g <= 12; ++$g) {
            $this->cron(sprintf('2026-12-%02d 07:00:00', $g));
        }
        self::assertSame(10, $this->conto($c)[0], 'al massimo 10 promemoria');
        self::assertSame('2026-12-10 07:00:00', $this->conto($c)[1], 'l\'ultimo è del decimo giorno');
        self::assertSame(8, $this->quanteA('ugo@x.it'), 'dal 3° al 10°: 8 in questo giro (i primi due erano prima di svuotare la posta)');
        self::assertSame(8, $this->quanteA('rita@x.it', self::OGGETTO_GESTORI), 'a chi gestisce dal 3° al 10°');
    }

    public function testScrittaUnaTrattaIPromemoriaSiFermano(): void
    {
        $c = $this->viaggio();
        $this->cron('2026-12-01 20:30:00');
        $this->cron('2026-12-02 07:00:00');
        self::assertSame(2, $this->quanteA('ugo@x.it'));

        $this->trattaScritta($c);
        $this->cron('2026-12-03 07:00:00');
        $this->cron('2026-12-04 07:00:00');
        self::assertSame(2, $this->quanteA('ugo@x.it'), 'con una tratta il diario c\'è: niente più promemoria');
        self::assertSame(0, $this->quanteA('rita@x.it', self::OGGETTO_GESTORI), 'e niente copia a chi gestisce');
        self::assertSame(2, $this->conto($c)[0]);
    }

    public function testChiGestisceEdEraAncheConducenteNonRiceveDueEmail(): void
    {
        $this->db->esegui("INSERT INTO risorse_responsabili (risorsa_id, persona_id, nominativo, email, puo_approvare) VALUES (?, 'P-MARIA', 'Maria Autista', 'maria@x.it', 0)", [$this->doblo]);
        $c = $this->viaggio();
        $this->db->esegui('UPDATE prenotazioni_risorse SET diario_promemoria_n = 2, diario_promemoria_il = ? WHERE codice = ?', ['2026-12-02 07:00:00', $c]);

        $this->cron('2026-12-03 07:00:00');
        self::assertSame(1, $this->quanteA('maria@x.it'), 'Maria ha il promemoria da conducente…');
        self::assertSame(0, $this->quanteA('maria@x.it', self::OGGETTO_GESTORI), '…e non anche la copia da responsabile');
        self::assertSame(1, $this->quanteA('rita@x.it', self::OGGETTO_GESTORI));
    }

    public function testMezzoSenzaResponsabiliNeGestoriNessunaCopiaAgliAmministratori(): void
    {
        // D4 punto 0: niente responsabili, niente indirizzi della risorsa, niente gestori dell'area → la copia non ripiega su Ada (amministratrice)
        $this->db->esegui('DELETE FROM risorse_responsabili WHERE risorsa_id = ?', [$this->doblo]);
        $this->db->esegui("UPDATE risorse SET email_notifiche = '' WHERE id = ?", [$this->doblo]);
        $this->db->esegui("UPDATE pagine_eventi SET gestore_utente_id = 0, gestori_utenti_ids = '', permessi_gestori_json = NULL WHERE id = ?", [self::AREA1]);
        $c = $this->viaggio();
        $this->db->esegui('UPDATE prenotazioni_risorse SET diario_promemoria_n = 2, diario_promemoria_il = ? WHERE codice = ?', ['2026-12-02 07:00:00', $c]);

        $this->cron('2026-12-03 07:00:00');
        self::assertSame(1, $this->quanteA('ugo@x.it'), 'il terzo promemoria a chi ha prenotato parte…');
        self::assertSame(3, $this->conto($c)[0]);
        self::assertSame([], array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => str_contains($m['oggetto'], self::OGGETTO_GESTORI))), '…ma nessuna copia a nessuno');
        self::assertSame(0, $this->quanteA('admin@x.it', 'Diario di bordo'), 'e meno che mai ad Ada, l\'amministratrice');
    }

    public function testIlPromemoriaUnicoDiPrimaContaComeIlPrimo(): void
    {
        // una prenotazione di prima di D3: il promemoria unico è partito (diario_promemoria_il scritto) ma il conto è 0
        $c = $this->viaggio();
        $this->db->esegui('UPDATE prenotazioni_risorse SET diario_promemoria_il = ? WHERE codice = ?', ['2026-12-01 20:30:00', $c]);

        $this->cron('2026-12-01 23:00:00');
        self::assertSame(0, $this->quanteA('ugo@x.it'), 'lo stesso giorno: no');
        $this->cron('2026-12-02 07:00:00');
        self::assertSame(1, $this->quanteA('ugo@x.it'), 'il giorno dopo riparte…');
        self::assertSame([2, '2026-12-02 07:00:00'], $this->conto($c), '…come secondo promemoria');
    }

    public function testNientePromemoriaPerIViaggiDiPiuDiTrentaGiorniFaONonConfermati(): void
    {
        $this->viaggio('RS-PD-VECCHIO', '2026-10-20');
        $this->viaggio('RS-PD-ANN', '2026-12-01');
        $this->db->esegui("UPDATE prenotazioni_risorse SET stato = 'annullata' WHERE codice = 'RS-PD-ANN'");

        self::assertSame(0, $this->cron('2026-12-02 07:00:00'));
        self::assertSame([], $this->mailer->inviate);
    }
}
