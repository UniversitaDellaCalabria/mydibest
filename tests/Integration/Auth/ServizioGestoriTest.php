<?php

declare(strict_types=1);

namespace Tests\Integration\Auth;

use App\Auth\Abilitazioni\ServizioGestori;
use App\Auth\Permessi;
use App\Auth\PermessiFabbrica;
use App\Core\App;
use App\Core\Schema\Definizioni;

/**
 * App\Auth\Abilitazioni\ServizioGestori: leggere e salvare «chi gestisce cosa» di una persona, scrivendo solo le differenze.
 * Profili e aree di prova sono quelli di ProfiliPannelloBase (4 docente senza nulla, 11 modulo Didattica, aree 10, 11 e 12).
 */
final class ServizioGestoriTest extends ProfiliPannelloBase
{
    private const DA = 1;

    protected function setUp(): void
    {
        parent::setUp();
        self::$conn->query('DROP TABLE IF EXISTS personale_ateneo');
        self::$conn->query(Definizioni::tabelle()['personale_ateneo']);
        $this->db->esegui("INSERT INTO personale_ateneo (id, cognome, nome, email) VALUES ('P4', 'Rossi', 'Ada', 'u4@prova.it'), ('P5', 'Bianchi', 'Ugo', 'altra@prova.it')");
    }

    private function servizio(): ServizioGestori
    {
        return App::get(ServizioGestori::class);
    }

    private function permessi(string $profilo): Permessi
    {
        return App::get(PermessiFabbrica::class)->per($this->utenti[$profilo]);
    }

    /** @return list<string> i perimetri scritti in tabella per l'utente, «tipo@pagina» */
    private function righe(int $uid): array
    {
        return array_map(static fn (array $r): string => $r['tipo'] . '@' . $r['pagina_id'], $this->db->righe('SELECT tipo, pagina_id FROM abilitazioni_ambito WHERE utente_id = ? ORDER BY tipo, pagina_id', [$uid]));
    }

    private function inAssistenza(string $email): int
    {
        return (int) $this->db->valore("SELECT COUNT(*) FROM uffici_persone p JOIN uffici u ON u.id = p.ufficio_id WHERE u.chiave = 'assistenza' AND p.email = ?", [$email]);
    }

    public function testDareUnAreaAChiHaLaDidatticaNonGliToglieLaDidattica(): void
    {
        $scelta = $this->servizio()->leggi(11);
        $this->assertSame(['didattica'], $scelta['moduli']);
        $scelta['aree'][10] = ['tutta' => true, 'tipi' => [], 'attivita' => []];

        $this->assertSame([], $this->servizio()->salva(11, $scelta, self::DA));

        $this->assertSame($scelta, $this->servizio()->leggi(11));
        $this->assertSame(['modulo_didattica@0'], $this->righe(11));
        $this->assertTrue($this->permessi('modulo_didattica')->didatticaTutto());
    }

    public function testUnAreaConId0NonToccaIModuli(): void
    {
        $this->servizio()->salva(11, ['aree' => [0 => ['tutta' => false, 'tipi' => [], 'attivita' => []]]], self::DA);

        $this->assertSame(['modulo_didattica@0'], $this->righe(11));
    }

    public function testFunzionalitaInDueModuliDiversiInsieme(): void
    {
        $this->assertSame([], $this->servizio()->salva(4, ['moduli' => [], 'funzioni' => ['fsl_convenzioni', 'modulo_pubblicazioni'], 'aree' => []], self::DA));

        $this->assertSame(['moduli' => [], 'funzioni' => ['fsl_convenzioni', 'modulo_pubblicazioni'], 'aree' => []], $this->servizio()->leggi(4));
        $p = $this->permessi('docente');
        $this->assertTrue($p->fslConvenzioni());
        $this->assertTrue($p->pubblicazioni());
        $this->assertFalse($p->fsl());
        $this->assertFalse($p->amministrazione());
    }

    public function testLeggiDopoSalvaRestituisceLaScelta(): void
    {
        $scelta = [
            'moduli' => ['fsl', 'forms'],
            'funzioni' => ['fsl_scuole', 'assistenza'],
            'aree' => [
                10 => ['tutta' => false, 'tipi' => ['progetti', 'eventi'], 'attivita' => [100, 101]],
                12 => ['tutta' => true, 'tipi' => [], 'attivita' => []],
            ],
        ];

        $this->assertSame([], $this->servizio()->salva(4, $scelta, self::DA));

        $this->assertSame($scelta, $this->servizio()->leggi(4));
    }

    public function testTogliereUnaSolaCosaLasciaLeAltre(): void
    {
        $scelta = ['moduli' => ['didattica', 'forms'], 'funzioni' => ['fsl_convenzioni', 'fsl_scuole', 'assistenza'], 'aree' => [10 => ['tutta' => false, 'tipi' => ['eventi'], 'attivita' => []]]];
        $this->servizio()->salva(4, $scelta, self::DA);

        $scelta['funzioni'] = ['fsl_scuole', 'assistenza'];
        $this->servizio()->salva(4, $scelta, self::DA);
        $this->assertSame($scelta, $this->servizio()->leggi(4));

        $scelta['moduli'] = ['didattica'];
        $this->servizio()->salva(4, $scelta, self::DA);
        $this->assertSame($scelta, $this->servizio()->leggi(4));
        $this->assertSame(['eventi@10', 'fsl_scuole@0', 'modulo_didattica@0'], $this->righe(4));
    }

    public function testTogliereLaFslToglieAncheIlVecchioModuloEIPerimetriFuoriCatalogoRestano(): void
    {
        $this->ambito(4, 'fsl');
        $this->ambito(4, 'modulo_fsl');
        $this->ambito(4, 'fuori_catalogo');
        $this->assertSame(['fsl'], $this->servizio()->leggi(4)['moduli']);

        $this->servizio()->salva(4, ['moduli' => [], 'funzioni' => []], self::DA);

        $this->assertSame(['fuori_catalogo@0'], $this->righe(4));
    }

    public function testChiHaSoloIlVecchioModuloFslNonVieneRiscritto(): void
    {
        $this->ambito(4, 'modulo_fsl');

        $this->servizio()->salva(4, $this->servizio()->leggi(4), self::DA);

        $this->assertSame(['modulo_fsl@0'], $this->righe(4));
    }

    public function testSpuntareIlModuloInteroNonCancellaFunzionalitaEAree(): void
    {
        $scelta = ['moduli' => [], 'funzioni' => ['fsl_convenzioni'], 'aree' => [11 => ['tutta' => true, 'tipi' => [], 'attivita' => []]]];
        $this->servizio()->salva(4, $scelta, self::DA);

        $scelta['moduli'] = ['fsl'];
        $this->servizio()->salva(4, $scelta, self::DA);

        $this->assertSame($scelta, $this->servizio()->leggi(4));
    }

    public function testAreaAssenteOUgualeRestaComEraAncheConIPermessiVecchi(): void
    {
        // il profilo 5 ha l'attività 100 con un permesso vecchio ({"5":{}})
        $json = fn (): string => (string) $this->db->valore('SELECT permessi_gestori_json FROM eventi WHERE id = 100');
        $prima = $this->servizio()->leggi(5);
        $this->assertSame([10 => ['tutta' => false, 'tipi' => [], 'attivita' => [100]]], $prima['aree']);

        $this->servizio()->salva(5, $prima, self::DA);
        $this->assertSame('{"5":{}}', $json(), 'area uguale: non si riscrive');

        $this->servizio()->salva(5, ['moduli' => ['forms'], 'funzioni' => [], 'aree' => []], self::DA);
        $this->assertSame('{"5":{}}', $json(), 'area assente: intatta');
        $this->assertSame($prima['aree'], $this->servizio()->leggi(5)['aree']);
    }

    public function testAreaPresenteEVuotaSiRevocaAncheDalGestorePrincipale(): void
    {
        $this->ambito(3, 'modulo_forms');
        $this->assertSame([10 => ['tutta' => true, 'tipi' => [], 'attivita' => []]], $this->servizio()->leggi(3)['aree']);

        $this->servizio()->salva(3, ['aree' => [10 => ['tutta' => false, 'tipi' => [], 'attivita' => []]]], self::DA);

        $this->assertSame([], $this->servizio()->leggi(3)['aree']);
        $this->assertSame(0, (int) $this->db->valore('SELECT gestore_utente_id FROM pagine_eventi WHERE id = 10'));
        $this->assertSame(['modulo_forms@0'], $this->righe(3));
    }

    public function testLeggeITreFormatiDeiGestori(): void
    {
        $this->db->esegui("UPDATE pagine_eventi SET gestori_utenti_ids = '9,4' WHERE id = 12");
        $this->db->esegui("UPDATE eventi SET gestori_utenti_ids = '4', archiviato = 1 WHERE id = 101");

        $this->assertSame([
            10 => ['tutta' => false, 'tipi' => [], 'attivita' => [101]],
            12 => ['tutta' => true, 'tipi' => [], 'attivita' => []],
        ], $this->servizio()->leggi(4)['aree']);
    }

    public function testLAssistenzaSiAggiungeESiToglieSenzaDareLaDidattica(): void
    {
        $this->assertSame([], $this->servizio()->salva(4, ['funzioni' => ['assistenza']], self::DA));

        $this->assertSame(1, $this->inAssistenza('u4@prova.it'));
        $this->assertSame(['assistenza'], $this->servizio()->leggi(4)['funzioni']);
        $p = $this->permessi('docente');
        $this->assertTrue($p->assistenza());
        $this->assertFalse($p->didatticaTutto(), 'chi ha solo l\'assistenza non ha tutta la Didattica');
        $this->assertFalse($p->didattica());

        $this->assertSame([], $this->servizio()->salva(4, ['funzioni' => []], self::DA));

        $this->assertSame(0, $this->inAssistenza('u4@prova.it'));
        $this->assertSame([], $this->servizio()->leggi(4)['funzioni']);
        $this->assertFalse($this->permessi('docente')->assistenza());
        $this->assertSame(1, $this->inAssistenza('u18@prova.it'), 'le altre persone dell\'ufficio restano');
    }

    public function testSenzaAnagrafeLAssistenzaDaUnAvvisoEIlRestoSiSalva(): void
    {
        $this->db->esegui('UPDATE utenti SET persona_id = NULL WHERE id = 4');

        $avvisi = $this->servizio()->salva(4, ['moduli' => ['forms'], 'funzioni' => ['assistenza', 'modulo_pubblicazioni']], self::DA);

        $this->assertCount(1, $avvisi);
        $this->assertStringContainsString('non è collegato all\'anagrafe', $avvisi[0]);
        $this->assertSame(['moduli' => ['forms'], 'funzioni' => ['modulo_pubblicazioni'], 'aree' => []], $this->servizio()->leggi(4));
    }

    public function testEmailDiversaDallAnagrafeDaUnAvvisoELaSpuntaSiPuoTogliere(): void
    {
        $avvisi = $this->servizio()->salva(5, ['funzioni' => ['assistenza']], self::DA);

        $this->assertCount(1, $avvisi);
        $this->assertStringContainsString('email verificata', $avvisi[0]);
        $this->assertSame(1, $this->inAssistenza('altra@prova.it'));
        $this->assertSame(['assistenza'], $this->servizio()->leggi(5)['funzioni'], 'la riga si riconosce dal collegamento all\'anagrafe');

        $this->servizio()->salva(5, ['funzioni' => []], self::DA);

        $this->assertSame(0, $this->inAssistenza('altra@prova.it'));
    }

    public function testUnaPersonaInUfficioSenzaCollegamentoSiRiconosceDallEmail(): void
    {
        $this->assertSame(['assistenza'], $this->servizio()->leggi(18)['funzioni']);

        $this->servizio()->salva(18, ['funzioni' => []], self::DA);

        $this->assertSame(0, $this->inAssistenza('u18@prova.it'));
    }

    public function testUtenteInesistente(): void
    {
        $this->assertSame(['Persona non trovata.'], $this->servizio()->salva(999, ['moduli' => ['forms']], self::DA));
        $this->assertSame([], $this->righe(999));
    }
}
