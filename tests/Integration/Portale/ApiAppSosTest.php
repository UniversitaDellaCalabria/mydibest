<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Csrf;
use App\Auth\Saml\CollegamentoAnagrafe;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Http\ControlloAccesso;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Rotta;
use App\Infrastructure\Storage\Upload;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaAppSos;
use App\Portale\Pagine\PaginaAppSosInterventi;
use App\Portale\Pagine\PaginaAppSosInvio;
use App\Portale\Pagine\PaginaAppSosSegnalazione;
use App\SosAule\AuleRepository;
use App\SosAule\FotoSos;
use App\SosAule\PersoneSos;
use App\SosAule\VociDiPartenza;

/**
 * API dell'app per «SOS aula» (api/app/v1/sos…), con MariaDB. Utenti: 2 = docente che segnala, 3 = referente dell'aula A, 4 = studente in servizio,
 * 5 = secondo studente in servizio, 6 = studente che non è in servizio, 7 = un altro docente.
 */
final class ApiAppSosTest extends PaginaSosBase
{
    private int $aula = 0;
    private int $aulaB = 0;
    private int $tipo = 0;
    private string $sito = '';

    protected function tabelle(): array
    {
        $t = Definizioni::tabelle();

        return parent::tabelle() + [
            'rate_limit_attempts' => $t['rate_limit_attempts'],
            'personale_modifiche' => $t['personale_modifiche'],
            'push_sottoscrizioni' => $t['push_sottoscrizioni'],
            'avvisi_ricevuti' => $t['avvisi_ricevuti'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->c->istanza(CollegamentoAnagrafe::class, new class () implements CollegamentoAnagrafe {
            public function collega(int $utenteId, string $emailSso): ?string
            {
                return null;
            }
        });
        VociDiPartenza::inserisci($this->db);
        $this->db->esegui('UPDATE impostazioni_sistema SET sos_aperto = 1 WHERE id = 1');
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (6, 'Docenti')");
        $this->db->esegui("UPDATE utenti SET ruoli_secondari = '6' WHERE id = 2");
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id, ruoli_secondari, persona_id) VALUES
            (3, 'Luca', 'Referente', 'referente@unical.it', 5, '', 'P-REF'),
            (4, 'Sara', 'Verdi', 'sara.verdi@studenti.unical.it', 5, '', NULL),
            (5, 'Gino', 'Neri', 'gino.neri@studenti.unical.it', 5, '', NULL),
            (6, 'Ugo', 'Bruni', 'ugo.bruni@studenti.unical.it', 5, '', NULL),
            (7, 'Paolo', 'Altro', 'altro@prova.it', 5, '6', NULL)");
        $this->db->esegui("INSERT INTO sos_studenti (nome, cognome, email, attivo, aggiunto_il) VALUES ('Sara', 'Verdi', 'sara.verdi@studenti.unical.it', 1, '2026-10-01 09:00:00'),
            ('Gino', 'Neri', 'gino.neri@studenti.unical.it', 1, '2026-10-01 09:00:00')");
        foreach (['P-REF' => 'referente@unical.it', 'P-B' => 'b.ref@unical.it'] as $persona => $email) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$persona, 'Nome', $persona, $email]);
        }
        $aule = $this->c->get(AuleRepository::class);
        $this->aula = $aule->aggiungi(['nome' => 'Aula A'], 1);
        $this->aulaB = $aule->aggiungi(['nome' => 'Aula B'], 1);
        self::assertTrue($this->c->get(PersoneSos::class)->aggiungiReferente('aula', $this->aula, 'P-REF', 1)->riuscito);
        self::assertTrue($this->c->get(PersoneSos::class)->aggiungiReferente('aula', $this->aulaB, 'P-B', 1)->riuscito);
        $this->tipo = (int) $this->db->valore("SELECT id FROM sos_tipi WHERE nome = 'Proiettore o schermo'");

        // le foto di prova vanno in una cartella temporanea e non arrivano da un modulo web (soloFileCaricati = false)
        $this->sito = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'api_app_sos_' . bin2hex(random_bytes(4));
        mkdir($this->sito, 0777, true);
        $this->c->istanza(FotoSos::class, new FotoSos($this->c->get(Upload::class), new Sito($this->sito, 'https://portale.test/mydibest'), 'uploads/sos/', false));
        $this->entra(2);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->sito . '/uploads/sos/{,.}[!.]*', GLOB_BRACE) ?: [], glob($this->sito . '/*.tmp') ?: []) as $f) {
            @unlink($f);
        }
        @rmdir($this->sito . '/uploads/sos');
        @rmdir($this->sito . '/uploads');
        @rmdir($this->sito);
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>} codice e corpo */
    private function chiama(string $classe, string $metodo, array $query = [], array $post = [], array $file = []): array
    {
        $pagina = $this->c->get($classe);
        $r = $pagina(Richiesta::finta($metodo, '/api/app/v1/sos', $query, $post, '', [], $file));

        return [$r->codice(), (array) json_decode($r->corpo(), true)];
    }

    /** @return array<string, string> */
    private function dati(int $aula = 0, string $testo = 'Il proiettore non si accende'): array
    {
        return ['aula_id' => (string) ($aula ?: $this->aula), 'tipo_id' => (string) $this->tipo, 'urgenza' => 'ferma', 'descrizione' => $testo];
    }

    private function segnala(int $aula = 0, string $testo = 'Il proiettore non si accende'): int
    {
        $prima = $this->sessione->dati;
        $this->entra(2);
        [, $j] = $this->chiama(PaginaAppSosInvio::class, 'POST', [], $this->dati($aula, $testo) + ['avvisato' => (string) ($aula ?: $this->aula)]);
        $this->sessione->dati = $prima;
        self::assertTrue($j['ok'] ?? false, (string) json_encode($j));

        return (int) $j['id'];
    }

    private function stato(int $id): string
    {
        return (string) $this->db->valore('SELECT stato FROM sos_segnalazioni WHERE id = ?', [$id]);
    }

    /** @return list<string> i testi dell'ultimo avviso di quella segnalazione ricevuto da quella persona */
    private function avvisi(int $utente, int $id): array
    {
        return array_map(static fn (array $a): string => (string) $a['testo'],
            $this->db->righe('SELECT testo FROM avvisi_ricevuti WHERE utente_id = ? AND tag = ? AND letto_il IS NULL', [$utente, 'sos-' . $id]));
    }

    public function testChiNonECollegatoRiceve401(): void
    {
        $this->sessione->dati = [];
        foreach ([[PaginaAppSos::class, 'GET'], [PaginaAppSosInvio::class, 'POST'], [PaginaAppSosSegnalazione::class, 'GET'],
            [PaginaAppSosInterventi::class, 'GET'], [PaginaAppSosInterventi::class, 'POST']] as [$classe, $metodo]) {
            self::assertSame(401, $this->chiama($classe, $metodo)[0], $classe . ' ' . $metodo);
        }
    }

    public function testAServizioSpentoNonSiVedeIlFormENonSiInvia(): void
    {
        $this->db->esegui('UPDATE impostazioni_sistema SET sos_aperto = 0 WHERE id = 1');

        [, $j] = $this->chiama(PaginaAppSos::class, 'GET');
        self::assertSame([false, false], [$j['aperto'], $j['puo_inviare']]);
        self::assertArrayNotHasKey('aule', $j);
        [, $j] = $this->chiama(PaginaAppSosInvio::class, 'POST', [], $this->dati());
        self::assertFalse($j['ok']);
        self::assertSame('Il servizio SOS aule non è attivo.', $j['errore']);
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM sos_segnalazioni'));
    }

    public function testIlDocenteVedeAuleETipiInviaESegueLoStato(): void
    {
        [, $j] = $this->chiama(PaginaAppSos::class, 'GET');
        self::assertTrue($j['puo_inviare']);
        self::assertFalse($j['interviene']);
        self::assertSame(['Aula A', 'Aula B'], array_column($j['aule'], 'nome'));
        self::assertContains('Proiettore o schermo', array_column($j['tipi'], 'nome'));
        self::assertSame(['ferma', 'aiuto', 'prossime'], array_column($j['urgenze'], 'id'));
        self::assertSame('', $j['sul_sito']);

        [, $j] = $this->chiama(PaginaAppSosInvio::class, 'POST', [], $this->dati());
        self::assertTrue($j['ok'], (string) json_encode($j));
        $id = (int) $j['id'];
        self::assertSame('inviata', $this->stato($id));

        [, $s] = $this->chiama(PaginaAppSosSegnalazione::class, 'GET', ['id' => (string) $id, 'auto' => '1']);
        self::assertSame('In attesa', $s['stato']);
        self::assertStringContainsString('inviata', $s['titolo']);
        self::assertSame('In attesa', $s['passi'][0]['titolo']);
        [, $j] = $this->chiama(PaginaAppSos::class, 'GET');
        self::assertSame(['sos.php?segnalazione=' . $id], array_column($j['mie'], 'link'));
    }

    public function testPerLaStessaAulaSiAvvisaPrimaDiInviareDiNuovo(): void
    {
        $this->segnala();

        [, $j] = $this->chiama(PaginaAppSosInvio::class, 'POST', [], $this->dati());
        self::assertFalse($j['ok']);
        self::assertTrue($j['doppione']);
        self::assertStringContainsString('c\'è già una segnalazione aperta', $j['errore']);
        [, $j] = $this->chiama(PaginaAppSosInvio::class, 'POST', [], $this->dati() + ['avvisato' => (string) $this->aula]);
        self::assertTrue($j['ok'], (string) json_encode($j));
    }

    public function testUnInvioIncompletoNonSalvaEDiceCosaManca(): void
    {
        [, $j] = $this->chiama(PaginaAppSosInvio::class, 'POST', [], ['aula_id' => (string) $this->aula, 'urgenza' => 'ferma']);
        self::assertFalse($j['ok']);
        self::assertArrayHasKey('tipo_id', $j['errori']);
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM sos_segnalazioni'));
    }

    public function testLaFotoSiSalvaEUnFileCheNonEUnImmagineOTroppoGrandeSiRifiuta(): void
    {
        $file = function (string $nome, string $contenuto, ?int $peso = null): array {
            $tmp = $this->sito . '/' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($tmp, $contenuto);

            return ['foto' => ['name' => $nome, 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => $peso ?? strlen($contenuto)]];
        };
        foreach ([$file('virus.jpg', '<?php echo 1;'), $file('grande.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 11 * 1024 * 1024)] as $sbagliato) {
            [, $j] = $this->chiama(PaginaAppSosInvio::class, 'POST', [], $this->dati(), $sbagliato);
            self::assertFalse($j['ok'], (string) json_encode($j));
            self::assertArrayHasKey('foto', $j['errori']);
        }
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM sos_segnalazioni'));

        [, $j] = $this->chiama(PaginaAppSosInvio::class, 'POST', [], $this->dati(), $file('aula.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')));
        self::assertTrue($j['ok'], (string) json_encode($j));
        $foto = (string) $this->db->valore('SELECT foto_path FROM sos_segnalazioni WHERE id = ?', [$j['id']]);
        self::assertFileExists($this->sito . '/' . $foto);
    }

    public function testIlReferenteVedeSoloLeSueAuleELaPrendeLasciandoUnAvvisoAgliStudenti(): void
    {
        $a = $this->segnala();
        $b = $this->segnala($this->aulaB, 'Guasto in B');
        self::assertNotEmpty($this->avvisi(4, $a), 'la richiesta nuova arriva anche agli studenti in servizio');
        $this->entra(3);

        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'GET');
        self::assertSame([$a], array_column($j['da_fare'], 'id'));
        self::assertContains('prendi', array_column($j['da_fare'][0]['pulsanti'], 'azione'));
        self::assertSame(403, $this->chiama(PaginaAppSosInterventi::class, 'GET', ['id' => (string) $b])[0]);
        self::assertSame(403, $this->chiama(PaginaAppSosInterventi::class, 'POST', [], ['id' => (string) $b, 'azione' => 'prendi'])[0]);

        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'POST', [], ['id' => (string) $a, 'azione' => 'prendi']);
        self::assertTrue($j['ok'], (string) json_encode($j));
        self::assertSame('presa', $this->stato($a));
        self::assertStringContainsString('non serve che tu vada', implode(' ', $this->avvisi(4, $a)), 'la notifica nuova si sostituisce con «presa»');
        self::assertCount(1, $this->avvisi(4, $a), 'stesso tag: resta un avviso solo');

        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'GET', ['id' => (string) $a]);
        $azioni = array_column($j['scelta']['pulsanti'], 'azione');
        self::assertContains('affida', $azioni);
        self::assertContains('chiudi', $azioni);
        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'POST', [], ['id' => (string) $a, 'azione' => 'chiudi', 'nota' => 'Lampada da ordinare']);
        self::assertTrue($j['ok'], (string) json_encode($j));
        self::assertSame('chiusa_non_risolta', $this->stato($a));
    }

    public function testIlReferenteMandaUnoStudente(): void
    {
        $a = $this->segnala();
        $this->entra(3);
        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'GET', ['id' => (string) $a]);
        self::assertEqualsCanonicalizing(['Sara Verdi', 'Gino Neri'], array_column($j['scelta']['studenti'], 'nome'));
        $sara = (int) $this->db->valore("SELECT id FROM sos_studenti WHERE cognome = 'Verdi'");

        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'POST', [], ['id' => (string) $a, 'azione' => 'affida', 'studente' => (string) $sara]);
        self::assertTrue($j['ok'], (string) json_encode($j));
        self::assertSame('assegnata', $this->stato($a));
        $this->entra(4);
        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'GET', ['id' => (string) $a]);
        self::assertContains('sto_andando', array_column($j['scelta']['pulsanti'], 'azione'));
    }

    public function testLoStudenteInServizioDiceCiPensoIoEIlSecondoArrivaTardi(): void
    {
        $a = $this->segnala();
        $b = $this->segnala($this->aulaB, 'Guasto in B');
        $this->entra(4);
        [, $j] = $this->chiama(PaginaAppSos::class, 'GET');
        self::assertTrue($j['interviene']);
        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'GET');
        self::assertEqualsCanonicalizing([$a, $b], array_column($j['da_fare'], 'id'), 'le richieste in attesa di tutte le aule');
        self::assertSame(['ci_penso_io'], array_column($j['da_fare'][0]['pulsanti'], 'azione'));

        [, $j] = $this->chiama(PaginaAppSosInterventi::class, 'POST', [], ['id' => (string) $a, 'azione' => 'ci_penso_io']);
        self::assertTrue($j['ok'], (string) json_encode($j));
        self::assertSame('in_corso', $this->stato($a));
        self::assertStringContainsString('non serve che tu vada', implode(' ', $this->avvisi(5, $a)));
        self::assertStringContainsString('Sara Verdi sta arrivando', implode(' ', $this->avvisi(2, $a)), 'il docente sa chi sta arrivando');
        $this->entra(2);
        [, $s] = $this->chiama(PaginaAppSosSegnalazione::class, 'GET', ['id' => (string) $a]);
        self::assertSame(['Intervento in corso', 'Verdi Sara sta andando'], [$s['stato'], $s['arriva']]);

        $this->entra(5);
        [$codice, $j] = $this->chiama(PaginaAppSosInterventi::class, 'POST', [], ['id' => (string) $a, 'azione' => 'ci_penso_io']);
        self::assertSame(200, $codice);
        self::assertFalse($j['ok']);
        self::assertStringContainsString('già in corso: l\'ha iniziato', $j['errore']);
        self::assertSame(403, $this->chiama(PaginaAppSosInterventi::class, 'GET', ['id' => (string) $a])[0]);
    }

    public function testChiNonEInServizioNonVedeEnonPrende(): void
    {
        $a = $this->segnala();
        foreach ([6, 7] as $utente) {
            $this->entra($utente);
            self::assertSame(403, $this->chiama(PaginaAppSosInterventi::class, 'GET')[0]);
            self::assertSame(403, $this->chiama(PaginaAppSosInterventi::class, 'POST', [], ['id' => (string) $a, 'azione' => 'ci_penso_io'])[0]);
            self::assertSame(403, $this->chiama(PaginaAppSosSegnalazione::class, 'GET', ['id' => (string) $a])[0], 'né lo stato di una segnalazione altrui');
        }
        self::assertSame('inviata', $this->stato($a));
    }

    public function testSenzaTokenIlNucleoRifiuta(): void
    {
        $a = $this->segnala();
        $this->entra(4);
        $passa = new class () implements ControlloAccesso {
            public function verifica(Rotta $rotta, Richiesta $richiesta): bool|Risposta
            {
                return true;
            }
        };
        $csrf = $this->c->get(Csrf::class);
        $nucleo = new Nucleo($this->c, Rotte::elenco(), $passa, $csrf, $this->c->get(\App\Auth\Flash::class), RADICE_SITO);
        $manda = static fn (string $indirizzo, array $p): Risposta => $nucleo->servi(Richiesta::finta('POST', '/mydibest/api/app/v1/sos/' . $indirizzo, [], $p, '/mydibest'));
        $post = ['id' => (string) $a, 'azione' => 'ci_penso_io'];

        self::assertSame(403, $manda('interventi', $post)->codice());
        self::assertSame(403, $manda('interventi', $post + ['csrf_token' => 'sbagliato'])->codice());
        self::assertSame('inviata', $this->stato($a));
        self::assertSame(200, $manda('interventi', $post + ['csrf_token' => (string) $csrf->token()])->codice());
        self::assertSame('in_corso', $this->stato($a));

        $this->entra(2);
        self::assertSame(403, $manda('invia', $this->dati($this->aulaB))->codice());
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM sos_segnalazioni'));
    }
}
