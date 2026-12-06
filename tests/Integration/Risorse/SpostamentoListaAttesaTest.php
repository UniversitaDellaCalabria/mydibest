<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Core\Sito;
use App\Infrastructure\Storage\Upload;
use App\Risorse\AllegatiRichieste;

/**
 * R11 punto 5: quando chi gestisce SPOSTA una prenotazione a orario dalla scheda, l'orario di prima è libero e la lista d'attesa viene avvisata come all'annullamento
 * (ListaAttesaRisorse::liberato con la prenotazione di PRIMA), solo dopo che lo spostamento è riuscito. «Oggi» = sabato 05/12/2026, ore 09:00; le date delle prove sono nel 2030
 * perché la lista d'attesa legge l'orologio vero del database (`inizio > NOW()`), così la prova non scade. Mercoledì 13/03/2030. Persone: Ugo (4) prenota, Maria (7) e Dario (6) sono
 * in coda, Gino (2) gestisce l'area 1 (Microscopio, slot da 60 minuti, fino a 4, lun-ven 9-13 e 14-18).
 */
final class SpostamentoListaAttesaTest extends MezzoPaginaBase
{
    private const GIORNO = '2030-03-13';

    private string $radiceFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sposta_attesa_' . bin2hex(random_bytes(4));
        mkdir($this->radiceFile, 0777, true);
        $sito = new Sito($this->radiceFile, 'https://portale.test/eventi');
        $this->c->istanza(Sito::class, $sito);
        $this->c->istanza(AllegatiRichieste::class, new AllegatiRichieste($this->c->get(Upload::class), $sito, false));
        $this->db->esegui("UPDATE pagine_eventi SET slug = 'laboratori' WHERE id = 1");
    }

    protected function tearDown(): void
    {
        $this->togli($this->radiceFile);
        parent::tearDown();
    }

    /** Una prenotazione del Microscopio (o di un'altra risorsa) scritta nel database: ritorna il codice. */
    private function prenotazione(int $utente, string $codice, string $dalle, string $alle, string $risorsa = 'Microscopio'): string
    {
        $u = $this->utente($utente);
        $this->db->esegui(
            'INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice, creata_il) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->ris[$risorsa], $utente, $u['nome'], $u['cognome'], strtolower((string) $u['email']), self::GIORNO . " $dalle:00", self::GIORNO . " $alle:00", 'Analisi dei campioni', 'confermata', $codice, '2026-12-04 15:30:00']
        );

        return $codice;
    }

    /** Una persona in lista d'attesa per l'orario indicato; $creata decide l'ordine in coda. Ritorna l'id. */
    private function inCoda(int $utente, string $dalle, string $alle, string $creata, string $risorsa = 'Microscopio'): int
    {
        $u = $this->utente($utente);

        return $this->db->inserisci(
            "INSERT INTO prenotazioni_risorse_attesa (risorsa_id, utente_id, nome, cognome, email, inizio, fine, n_slot, motivo, stato, creata_il) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 'Analisi', 'attesa', ?)",
            [$this->ris[$risorsa], $utente, $u['nome'], $u['cognome'], strtolower((string) $u['email']), self::GIORNO . " $dalle:00", self::GIORNO . " $alle:00", $creata]
        );
    }

    private function stato(int $attesa): string
    {
        return (string) $this->db->valore('SELECT stato FROM prenotazioni_risorse_attesa WHERE id = ?', [$attesa]);
    }

    /** @return list<array{a: string, oggetto: string, corpo: string, colore: ?string, allegati: array<int, mixed>}> */
    private function email(string $a): array
    {
        return array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a));
    }

    /** Il modulo di modifica della scheda, come lo manda chi gestisce. @param array<string, mixed> $extra */
    private function modulo(array $extra = []): array
    {
        return $extra + ['azione' => 'modifica', 'giorno' => self::GIORNO, 'ora' => '10:00', 'slot' => '1', 'motivo' => 'Analisi dei campioni', 'nota' => ''];
    }

    public function testSpostareLaPrenotazioneAvvisaIlPrimoInCodaPerLOrarioDiPrima(): void
    {
        $c = $this->prenotazione(4, 'RS-SP1', '10:00', '11:00');
        $maria = $this->inCoda(7, '10:00', '11:00', '2026-12-04 09:00:00');
        $dario = $this->inCoda(6, '10:00', '11:00', '2026-12-04 10:00:00');
        $altraRisorsa = $this->inCoda(6, '10:00', '11:00', '2026-12-04 08:00:00', 'Laser');
        $altroOrario = $this->inCoda(6, '15:00', '16:00', '2026-12-04 08:00:00');

        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['ora' => '14:00']));
        self::assertSame(303, $r->codice());
        self::assertSame(self::GIORNO . ' 14:00:00', $this->prenotazioneDi($c)['inizio']);

        self::assertSame('avvisata', $this->stato($maria), 'il primo in coda per le 10:00 è stato avvisato');
        self::assertSame('attesa', $this->stato($dario), 'il secondo aspetta: si avvisa una persona alla volta');
        self::assertSame('attesa', $this->stato($altraRisorsa), 'un\'altra risorsa non c\'entra');
        self::assertSame('attesa', $this->stato($altroOrario), 'un altro orario non c\'entra');

        $mail = $this->email('maria@x.it');
        self::assertCount(1, $mail);
        self::assertSame('Si è liberato uno slot: Microscopio – 13/03 10:00', $mail[0]['oggetto']);
        self::assertStringContainsString('13/03/2030 10:00–11:00', $mail[0]['corpo']);
        self::assertSame([], $this->email('dario@x.it'));
        self::assertCount(1, $this->email('ugo@x.it'), 'chi ha prenotato riceve, come prima, l\'email della modifica');
    }

    public function testSeIlNuovoOrarioSiSovrappongoAlVecchioSiAvvisaSoloPerLaParteLibera(): void
    {
        $c = $this->prenotazione(4, 'RS-SP2', '10:00', '12:00');
        // in coda per 11:00-12:00 da prima: sarebbe il primo avvisato se si guardasse tutto l'orario di prima, ma alle 11:00 la risorsa è ancora occupata
        $ancoraOccupato = $this->inCoda(6, '11:00', '12:00', '2026-12-04 08:00:00');
        $libero = $this->inCoda(7, '10:00', '11:00', '2026-12-04 09:00:00');

        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['ora' => '11:00', 'slot' => '2']));
        self::assertSame(303, $r->codice());
        $p = $this->prenotazioneDi($c);
        self::assertSame([self::GIORNO . ' 11:00:00', self::GIORNO . ' 13:00:00'], [$p['inizio'], $p['fine']]);

        self::assertSame('avvisata', $this->stato($libero), 'le 10:00-11:00 sono libere');
        self::assertSame('attesa', $this->stato($ancoraOccupato), 'le 11:00-12:00 sono ancora occupate dalla prenotazione spostata');
        self::assertCount(1, $this->email('maria@x.it'));
        self::assertSame([], $this->email('dario@x.it'));
    }

    public function testUnaModificaCheNonSpostaNonAvvisaNessuno(): void
    {
        $c = $this->prenotazione(4, 'RS-SP3', '10:00', '11:00');
        $maria = $this->inCoda(7, '10:00', '11:00', '2026-12-04 09:00:00');

        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['motivo' => 'Un altro motivo']));
        self::assertSame(303, $r->codice());
        self::assertSame('Un altro motivo', $this->prenotazioneDi($c)['motivo']);

        self::assertSame('attesa', $this->stato($maria), 'l\'orario è lo stesso: niente si è liberato');
        self::assertSame([], $this->email('maria@x.it'));
    }

    public function testUnoSpostamentoRifiutatoNonAvvisaNessuno(): void
    {
        $c = $this->prenotazione(4, 'RS-SP4', '10:00', '11:00');
        $this->prenotazione(7, 'RS-OCCUPATA', '14:00', '15:00');
        $maria = $this->inCoda(7, '10:00', '11:00', '2026-12-04 09:00:00');
        $prima = $this->prenotazioneDi($c);

        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['ora' => '14:00']));
        self::assertSame(422, $r->codice());
        self::assertStringContainsString('già prenotata', $r->corpo());

        self::assertSame($prima, $this->prenotazioneDi($c), 'niente è cambiato');
        self::assertSame('attesa', $this->stato($maria), 'l\'orario di prima è ancora occupato: nessun avviso');
        self::assertSame([], $this->email('maria@x.it'));
    }

    public function testUnMezzoNonHaLaListaDAttesa(): void
    {
        $c = $this->inserisci(4, self::GIORNO . ' 08:00:00', '2030-03-14 18:00:00', 'RS-SPMEZZO');
        $id = $this->db->inserisci(
            "INSERT INTO prenotazioni_risorse_attesa (risorsa_id, utente_id, nome, cognome, email, inizio, fine, n_slot, motivo, stato, creata_il) VALUES (?, 7, 'Maria', 'Autista', 'maria@x.it', ?, ?, 1, 'Viaggio', 'attesa', '2026-12-04 09:00:00')",
            [$this->doblo, self::GIORNO . ' 08:00:00', self::GIORNO . ' 10:00:00']
        );

        $r = $this->pagina(2, $c, 'POST', ['azione' => 'modifica', 'inizio' => '2030-03-15T08:00', 'fine' => '2030-03-16T18:00', 'motivo' => 'Missione', 'nota' => '']);
        self::assertSame(303, $r->codice());
        self::assertSame('2030-03-15 08:00:00', $this->prenotazioneDi($c)['inizio']);

        self::assertSame('attesa', $this->stato($id), 'i mezzi «dal… al…» non hanno la lista d\'attesa: niente avvisi');
        self::assertSame([], $this->email('maria@x.it'));
    }
}
