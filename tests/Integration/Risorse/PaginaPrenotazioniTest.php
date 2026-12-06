<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\Pagine\PaginaPrenotazioni;

/**
 * R11: la pagina «Prenotazioni» (prenotazioni.php, PaginaPrenotazioni): le aree di tipo calendario visibili divise per tipo di risorsa (Laboratori, Aule, Parco auto, Altro), le
 * nascoste solo a chi le gestisce con l'etichetta «Nascosta», in alto «Le mie prenotazioni e richieste» e, a chi gestisce, «Le mie risorse»; chi non è collegato vede l'elenco
 * senza i collegamenti personali. Il modello VERO in una radice temporanea con testate finte.
 * Dati: area 1 «Laboratori» (Microscopio e Laser, laboratori, e il Doblò, un mezzo: compare in due gruppi), area 2 «Aule» (Aula magna), area 3 «Sportelli» NASCOSTA con uno sportello
 * (gestita da Gea), area 4 di un altro tipo (eventi: non c'entra). Persone: Ada (1) amministratrice, Gino (2) gestisce l'area 1, Rita (3) è referente del Microscopio, Ugo (4) è un
 * estraneo, Gea (5) gestisce le aree 2 e 3.
 */
final class PaginaPrenotazioniTest extends MezzoPaginaBase
{
    protected function setUp(): void
    {
        parent::setUp();
        copy(RADICE_SITO . '/viste/pubblico/prenotazioni.php', $this->radiceVista . '/viste/pubblico/prenotazioni.php');
        $this->db->esegui('ALTER TABLE pagine_eventi ADD COLUMN visibile TINYINT NOT NULL DEFAULT 1');
        $this->db->esegui("ALTER TABLE pagine_eventi ADD COLUMN sottotitolo VARCHAR(255) DEFAULT ''");
        $this->db->esegui("UPDATE pagine_eventi SET sottotitolo = 'Strumenti e analisi' WHERE id = 1");
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo, gestore_utente_id, visibile, sottotitolo, tipo_area) VALUES (3, 'sportelli', 'Sportelli', 5, 0, 'Appuntamenti con gli uffici', 'calendario')");
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo, gestore_utente_id, visibile, tipo_area) VALUES (4, 'incontri', 'Incontri', 5, 1, 'eventi')");
        $this->ris['Sportello'] = $this->risorsa(3, 'Sportello', 'sportello');
        $this->ris['Aula incontri'] = $this->risorsa(4, 'Aula incontri', 'aula');
    }

    private function apri(?int $utenteId): Risposta
    {
        unset($this->sessione->dati['utente_id']);
        if ($utenteId !== null) {
            $this->sessione->dati['utente_id'] = $utenteId;
        }

        return $this->c->get(PaginaPrenotazioni::class)(Richiesta::finta('GET', '/prenotazioni.php'));
    }

    /** Il pezzo di pagina di un gruppo («laboratori», «aule», «auto», «altro»), o '' se non c'è. */
    private function gruppo(string $html, string $chiave): string
    {
        return preg_match('~<section[^>]*id="gruppo-' . $chiave . '".*?</section>~s', $html, $m) === 1 ? $m[0] : '';
    }

    public function testElencoDelleAreeDivisoPerTipoDiRisorsa(): void
    {
        $r = $this->apri(null);
        self::assertSame(200, $r->codice());
        $html = $r->corpo();

        $lab = $this->gruppo($html, 'laboratori');
        $aule = $this->gruppo($html, 'aule');
        $auto = $this->gruppo($html, 'auto');
        self::assertStringContainsString('Laboratori', $lab);
        self::assertStringContainsString('href="laboratori.php"', $lab);
        self::assertStringContainsString('Strumenti e analisi', $lab, 'il sottotitolo dell\'area');
        self::assertStringContainsString('2 risorse', $lab, 'solo i laboratori dell\'area, non il mezzo');
        self::assertStringContainsString('href="aule.php"', $aule);
        self::assertStringContainsString('1 risorsa<', $aule);
        self::assertStringContainsString('Parco auto', $auto);
        self::assertStringContainsString('href="laboratori.php"', $auto, 'l\'area che ha anche un mezzo compare anche tra le auto');
        self::assertStringContainsString('1 risorsa<', $auto);
        self::assertSame('', $this->gruppo($html, 'altro'), 'l\'unica area di «Altro» è nascosta: il gruppo non c\'è');
        self::assertStringNotContainsString('incontri.php', $html, 'un\'area che non è di tipo calendario non c\'entra');
        self::assertLessThan(strpos($html, 'id="gruppo-aule"'), strpos($html, 'id="gruppo-laboratori"'), 'ordine: laboratori, aule, auto');
        self::assertLessThan(strpos($html, 'id="gruppo-auto"'), strpos($html, 'id="gruppo-aule"'));
    }

    public function testChiNonECollegatoVedeLElencoSenzaICollegamentiPersonali(): void
    {
        $html = $this->apri(null)->corpo();

        self::assertStringNotContainsString('miei_eventi.php', $html);
        self::assertStringNotContainsString('Le mie prenotazioni e richieste', $html);
        self::assertStringNotContainsString('risorse_responsabile.php', $html);
        self::assertStringContainsString('saml_login.php?redirect=prenotazioni.php', $html, 'l\'invito ad accedere');
        self::assertStringContainsString('href="laboratori.php"', $html, 'ma l\'elenco c\'è');
        self::assertStringNotContainsString('Nascosta', $html);
    }

    public function testIlCollegamentoLeMiePrenotazioniELeMieRisorse(): void
    {
        // chi non gestisce niente: solo le sue prenotazioni e richieste
        $ugo = $this->apri(4)->corpo();
        self::assertStringContainsString('href="miei_eventi.php#mie-richieste"', $ugo);
        self::assertStringContainsString('Le mie prenotazioni e richieste', $ugo);
        self::assertStringNotContainsString('risorse_responsabile.php', $ugo);
        self::assertStringNotContainsString('saml_login.php', $ugo, 'chi è collegato non ha bisogno dell\'invito');

        // il referente, il gestore di un'area e l'amministratrice: anche «Le mie risorse»
        foreach ([3 => 'il referente', 2 => 'il gestore dell\'area', 5 => 'la gestora di altre aree', 1 => 'l\'amministratrice'] as $uid => $chi) {
            $html = $this->apri($uid)->corpo();
            self::assertStringContainsString('href="miei_eventi.php#mie-richieste"', $html, $chi);
            self::assertStringContainsString('href="risorse_responsabile.php"', $html, $chi);
            self::assertStringContainsString('Le mie risorse', $html, $chi);
        }
        // in alto: prima dei gruppi
        $html = $this->apri(3)->corpo();
        self::assertLessThan(strpos($html, 'id="gruppo-laboratori"'), strpos($html, 'miei_eventi.php#mie-richieste'));
    }

    public function testUnAreaNascostaLaVedeSoloChiLaGestisceConLEtichetta(): void
    {
        // gli altri non la vedono: né chi non è collegato, né un estraneo, né il referente di un'altra risorsa, né chi gestisce un'altra area
        foreach ([[null, 'chi non è collegato'], [4, 'un\'estranea'], [3, 'il referente del Microscopio'], [2, 'il gestore dell\'area 1']] as [$uid, $chi]) {
            $html = $this->apri($uid)->corpo();
            self::assertStringNotContainsString('sportelli.php', $html, $chi);
            self::assertStringNotContainsString('Nascosta', $html, $chi);
            self::assertSame('', $this->gruppo($html, 'altro'), $chi);
        }

        // la gestora dell'area e l'amministratrice sì, in «Altro», con l'etichetta
        foreach ([5 => 'la gestora dell\'area', 1 => 'l\'amministratrice'] as $uid => $chi) {
            $altro = $this->gruppo($this->apri($uid)->corpo(), 'altro');
            self::assertStringContainsString('Altro', $altro, $chi);
            self::assertStringContainsString('href="sportelli.php"', $altro, $chi);
            self::assertStringContainsString('Nascosta', $altro, $chi);
            self::assertStringContainsString('Appuntamenti con gli uffici', $altro, $chi);
        }

        // pubblicata: la vedono tutti, senza etichetta
        $this->db->esegui('UPDATE pagine_eventi SET visibile = 1 WHERE id = 3');
        $altro = $this->gruppo($this->apri(null)->corpo(), 'altro');
        self::assertStringContainsString('href="sportelli.php"', $altro);
        self::assertStringNotContainsString('Nascosta', $altro);
    }

    public function testSenzaRisorsePrenotabiliLAreaNonCompare(): void
    {
        // un'area senza risorse prenotabili (tutte spente) non compare; senza nessuna area la pagina lo dice
        $this->db->esegui('UPDATE risorse SET attiva = 0 WHERE pagina_id = 2');
        self::assertSame('', $this->gruppo($this->apri(null)->corpo(), 'aule'));
        $this->db->esegui('UPDATE risorse SET attiva = 0');
        $html = $this->apri(1)->corpo();
        self::assertStringContainsString('id="pn-vuoto"', $html);
        self::assertStringContainsString('Non ci sono ancora', $html);
    }

    public function testUnIndirizzoStranoNonDiventaMaUnCollegamentoConDuePunti(): void
    {
        $this->db->esegui("UPDATE pagine_eventi SET slug = 'javascript:alert(1)//' WHERE id = 2");
        $html = $this->apri(null)->corpo();

        self::assertStringNotContainsString('href="javascript:', $html);
        self::assertStringContainsString('href="javascript%3Aalert%281%29%2F%2F.php"', $html);
    }
}
