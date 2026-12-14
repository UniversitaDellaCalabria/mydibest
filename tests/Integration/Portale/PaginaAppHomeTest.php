<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaAppHome;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\ConDirezione;
use Tests\Integration\Iscrizioni\IscrizioniBase;

/** API dell'app Android «home» (GET api/app/v1/home): prossimo passo, cose da fare, prossimi eventi e prenotazioni, solo di chi è entrato. */
final class PaginaAppHomeTest extends IscrizioniBase
{
    use ConDirezione;

    private const DOCENTE = 7;
    private const STUDENTE = 8;
    private const ALTRO = 9;

    /** Tabelle con lo schema vero (colonne aggiunte comprese): quelle di «Da fare per te» e delle risorse. */
    private const REALI = ['pratiche', 'pratiche_conferme', 'pratiche_firme', 'didattica_moduli', 'tutorato_incarichi', 'tutorato_registro', 'tutorato_docenti', 'risorse', 'risorse_responsabili', 'prenotazioni_risorse',
                           'didattica_sedute', 'didattica_consigli_persone', 'valutazioni_fsl', 'partecipanti_prenotazione', 'convenzioni_tesi', 'operatori_sostituzioni', 'tutorato_bandi', 'risorse_uffici', 'richieste_risorse', 'risorse_diario_tratte'];

    protected function tabelle(): array
    {
        return [
            ...parent::tabelle(),
            ...$this->tabelleUffici(),
            'utenti' => "CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100) DEFAULT '', cognome VARCHAR(100) DEFAULT '', email VARCHAR(150) DEFAULT '', scuola_codice VARCHAR(10) NULL,
                email_personalizzata TINYINT DEFAULT 0, email_verificata_il DATETIME NULL, codice_fiscale VARCHAR(20) DEFAULT '', ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(100) DEFAULT '')",
            'impostazioni_sistema' => "CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, direttore_assente TINYINT(1) NOT NULL DEFAULT 0, direttore_assente_fino DATE NULL, direttore_assente_da VARCHAR(150) NOT NULL DEFAULT '', direttore_assente_il DATETIME NULL)",
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $definizioni = Definizioni::tabelle();
        $colonne = Definizioni::colonne();
        foreach (self::REALI as $t) {
            self::$conn->query("DROP TABLE IF EXISTS `$t`");
            self::$conn->query($definizioni[$t]);
            foreach ($colonne[$t] ?? [] as $spec) {
                self::$conn->query("ALTER TABLE `$t` " . (is_array($spec) ? $spec[0] : $spec));
            }
        }
        $this->c->istanza(Orologio::class, new OrologioFisso('2026-12-13 10:00:00'));
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id) VALUES (?, 'Mario', 'Bianchi', 'mario.bianchi@unical.it', 4), (?, 'Luca', 'Rossi', 'luca@studenti.unical.it', 3), (?, 'Ada', 'Verdi', 'ada@unical.it', 3)",
            [self::DOCENTE, self::STUDENTE, self::ALTRO]);
    }

    /** @return array<string, mixed> la risposta della Home per quella persona */
    private function home(int $utente): array
    {
        $this->sessione->scrivi('utente_id', $utente);
        $r = $this->chiedi();
        self::assertSame(200, $r->codice());

        return json_decode($r->corpo(), true, 16, JSON_THROW_ON_ERROR);
    }

    private function chiedi(string $metodo = 'GET'): Risposta
    {
        return ($this->c->get(PaginaAppHome::class))(Richiesta::finta($metodo, '/mydibest/api/app/v1/home'));
    }

    private function firmaDaFare(string $email, int $giorniFa, string $cognome = 'Rossi'): void
    {
        $this->db->esegui("INSERT IGNORE INTO didattica_moduli (id, titolo, tipo) VALUES (1, 'Attestato', 'online')");
        $p = $this->db->inserisci("INSERT INTO pratiche (modulo_id, utente_id, codice, nome, cognome, stato, creata_il) VALUES (1, 99, ?, 'Luca', ?, 'in_lavorazione', NOW())", ['PR-' . $giorniFa . '-' . random_int(1000, 9999), $cognome]);
        $this->db->esegui("INSERT INTO pratiche_firme (pratica_id, passo, tipo, nome, email, token, richiesta_il) VALUES (?, 1, 'persona', 'x', ?, ?, NOW() - INTERVAL " . $giorniFa . ' DAY)', [$p, $email, 'tk' . $giorniFa]);
    }

    private function risorsa(int $utente, string $inizio, string $stato = 'confermata', string $codice = 'R1'): void
    {
        $this->db->esegui("INSERT IGNORE INTO risorse (id, pagina_id, nome, luogo) VALUES (1, 1, 'Aula studio', 'Cubo 4B')");
        $this->db->esegui('INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, inizio, fine, stato, codice) VALUES (1, ?, ?, ? + INTERVAL 1 HOUR, ?, ?)', [$utente, $inizio, $inizio, $stato, $codice]);
    }

    public function testChiNonEEntratoRiceve401(): void
    {
        $r = $this->chiedi();
        self::assertSame(401, $r->codice());
        self::assertSame(['ok' => false, 'errore' => 'Non sei collegato.'], json_decode($r->corpo(), true));

        $this->sessione->scrivi('utente_id', 999);
        self::assertSame(401, $this->chiedi()->codice(), 'un account cancellato non è più collegato');
    }

    public function testSenzaNienteLaHomeEVuota(): void
    {
        $d = $this->home(self::STUDENTE);

        self::assertSame('Luca', $d['nome']);
        self::assertNull($d['prossimo_passo']);
        self::assertSame(['totale' => 0, 'voci' => []], $d['da_fare']);
        self::assertSame([], $d['eventi']);
        self::assertSame([], $d['risorse']);
        self::assertSame('area_personale.php', $d['link_area']);
    }

    public function testDocenteCoseDaFareDallaPiuUrgenteSoloLePrimeCinque(): void
    {
        foreach ([1, 2, 3, 4, 5, 6] as $giorni) {
            $this->firmaDaFare('mario.bianchi@unical.it', $giorni, 'Studente' . $giorni);
        }
        $this->firmaDaFare('ada@unical.it', 40, 'DiUnAltro');

        $d = $this->home(self::DOCENTE);

        self::assertSame(6, $d['da_fare']['totale']);
        self::assertCount(5, $d['da_fare']['voci']);
        self::assertSame('Attestato · Studente6 Luca', $d['prossimo_passo']['titolo'], 'a parità di scadenza, quella che aspetta da più giorni');
        self::assertSame($d['prossimo_passo'], $d['da_fare']['voci'][0], 'il prossimo passo è la prima delle cose da fare');
        self::assertSame('firma_pratica.php?t=tk6', $d['prossimo_passo']['link']);
        self::assertSame('Documenti da firmare', $d['prossimo_passo']['gruppo']);
        self::assertStringNotContainsString('DiUnAltro', json_encode($d));
        self::assertSame(6, $this->sessione->leggi('da_fare_contatore')['n'], 'la barra mostra lo stesso numero');
    }

    public function testDocenteIProssimiEventiEPrenotazioniSonoSoloISuoiEDalPiuVicino(): void
    {
        [$tardi] = $this->evento(10, [['data_turno' => '2999-05-20', 'nome_turno' => 'Gruppo B']]);
        [$presto] = $this->evento(11, [['data_turno' => '2999-01-10']]);
        [$attesa] = $this->evento(12, [['data_turno' => '2999-02-01']]);
        [$quarto] = $this->evento(13, [['data_turno' => '2999-06-01']]);
        [$annullato] = $this->evento(14, [['data_turno' => '2999-01-01']]);
        [$passato] = $this->evento(15, [['data_turno' => '2000-01-01']]);
        [$altrui] = $this->evento(16, [['data_turno' => '2999-01-02']]);
        $mia = ['utente_id' => self::DOCENTE, 'email' => 'mario.bianchi@unical.it'];
        $idTardi = $this->pren($tardi, 'confermata', $mia);
        $this->pren($presto, 'confermata', $mia);
        $this->pren($attesa, 'in_attesa', $mia);
        $this->pren($quarto, 'confermata', $mia);
        $this->pren($annullato, 'annullata', $mia);
        $this->pren($passato, 'confermata', $mia);
        $this->pren($altrui, 'confermata', ['utente_id' => self::ALTRO, 'email' => 'ada@unical.it']);

        $this->risorsa(self::DOCENTE, '2999-02-02 09:00:00', 'da_approvare', 'MIA2');
        $this->risorsa(self::DOCENTE, '2999-01-05 09:00:00', 'confermata', 'MIA1');
        $this->risorsa(self::DOCENTE, '2020-01-05 09:00:00', 'confermata', 'VECCHIA');
        $this->risorsa(self::ALTRO, '2999-01-01 09:00:00', 'confermata', 'ALTRUI');

        $d = $this->home(self::DOCENTE);

        self::assertSame(['Evento 11', 'Evento 12', 'Evento 10'], array_column($d['eventi'], 'titolo'), 'i primi tre dal più vicino; niente annullati, passati o di altri');
        self::assertSame(['', 'Lista d\'attesa', ''], array_column($d['eventi'], 'stato'));
        self::assertSame('10/01/2999 · 10:00–12:00', $d['eventi'][0]['quando']);
        self::assertSame('OpenLab · Gruppo B', $d['eventi'][2]['sottotitolo']);
        self::assertSame('miei_eventi.php#prenotazione-' . $idTardi, $d['eventi'][2]['link']);
        self::assertSame(['prenotazione_risorsa.php?c=MIA1', 'prenotazione_risorsa.php?c=MIA2'], array_column($d['risorse'], 'link'));
        self::assertSame(['', 'In attesa di approvazione'], array_column($d['risorse'], 'stato'));
        self::assertSame('Aula studio', $d['risorse'][0]['titolo']);
        self::assertSame('OpenLab · Cubo 4B', $d['risorse'][0]['sottotitolo']);
        self::assertStringContainsString('05/01/2999, 09:00–10:00', $d['risorse'][0]['quando']);
    }

    public function testStudenteVedeLaSuaPraticaDaIntegrareENonLeCoseDelDocente(): void
    {
        $this->firmaDaFare('mario.bianchi@unical.it', 3);
        $this->db->esegui("INSERT INTO pratiche (id, modulo_id, utente_id, codice, nome, cognome, stato, creata_il) VALUES (500, 1, ?, 'PR-STU', 'Luca', 'Rossi', 'integrazione', NOW())", [self::STUDENTE]);
        [$t] = $this->evento(10, [['data_turno' => '2999-01-10']]);
        $this->pren($t, 'richiesta_conferma', ['utente_id' => self::STUDENTE, 'email' => 'luca@studenti.unical.it', 'id' => 77]);

        $d = $this->home(self::STUDENTE);

        self::assertContains('pratiche.php?id=500', array_column($d['da_fare']['voci'], 'link'));
        self::assertStringNotContainsString('firma_pratica.php', json_encode($d));
        self::assertSame('Posto disponibile: conferma', $d['eventi'][0]['stato']);
        self::assertSame('miei_eventi.php?conferma_posto=77', $d['eventi'][0]['link']);
    }

    public function testConUnEmailNonConfermataNonSiVedonoLeCoseTrovateSoloPerEmail(): void
    {
        $this->db->esegui("UPDATE utenti SET email = 'mario.bianchi@unical.it', email_personalizzata = 1 WHERE id = ?", [self::ALTRO]);
        $this->firmaDaFare('mario.bianchi@unical.it', 3);
        [$t] = $this->evento(10, [['data_turno' => '2999-01-10']]);
        $this->pren($t, 'confermata', ['utente_id' => null, 'email' => 'mario.bianchi@unical.it']);

        $d = $this->home(self::ALTRO);

        self::assertSame(0, $d['da_fare']['totale']);
        self::assertSame([], $d['eventi']);
    }

    public function testSoloLetturaEIndirizzoConLaVersione(): void
    {
        $this->sessione->scrivi('utente_id', self::DOCENTE);

        self::assertSame(405, $this->chiedi('POST')->codice());
        $rotta = Nucleo::rottaDi(Rotte::elenco(), Richiesta::finta('GET', '/mydibest/api/app/v1/home', cartella: '/mydibest'));
        self::assertSame(PaginaAppHome::class, $rotta?->pagina);
    }
}
