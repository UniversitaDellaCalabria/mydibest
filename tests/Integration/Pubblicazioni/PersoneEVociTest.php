<?php

declare(strict_types=1);

namespace Tests\Integration\Pubblicazioni;

use App\Core\Container;
use App\Core\Database;
use App\Core\Schema\Definizioni;
use App\Pubblicazioni\PersonePubblicazioni;
use Tests\Integration\DatabaseDiProva;

/**
 * Passo 2 (v171), con MariaDB: i primi approvatori con le voci di «A chi è rivolto» (aggiungi e collega vogliono almeno una voce, tutte valide), i permessi per persona_id
 * (mai per email), le voci scoperte (solo con un account) e i rifiuti di togli/collega quando una richiesta in attesa resterebbe senza nessuno che possa deciderla.
 */
final class PersoneEVociTest extends DatabaseDiProva
{
    private PersonePubblicazioni $persone;

    protected function tabelle(): array
    {
        return [
            'pubblicazioni' => Definizioni::tabelle()['pubblicazioni'],
            'pubblicazioni_persone' => Definizioni::tabelle()['pubblicazioni_persone'],
            'personale_ateneo' => Definizioni::tabelle()['personale_ateneo'],
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100), email VARCHAR(150) DEFAULT NULL, persona_id VARCHAR(80) DEFAULT NULL, ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(255) DEFAULT \'\')',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
        ];
    }

    protected function setUp(): void
    {
        if (self::$conn !== null) {
            self::$conn->query('DROP TABLE IF EXISTS `pubblicazioni_allegati`'); // punta a pubblicazioni (chiave esterna): va tolta per prima
        }
        parent::setUp();
        // persone in anagrafe: tre con un account (P-ANNA, P-BRUNO, P-DIR), una senza (P-SENZA)
        foreach ([['P-ANNA', 'Anna', 'Rossi'], ['P-BRUNO', 'Bruno', 'Bianchi'], ['P-DIR', 'Dario', 'Direttore'], ['P-REV', 'Rita', 'Revisora'], ['P-SENZA', 'Sara', 'Senzaaccount']] as [$id, $n, $c]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$id, $n, $c, strtolower($n . '.' . $c) . '@unical.it']);
        }
        $i = 1;
        foreach (['P-ANNA', 'P-BRUNO', 'P-DIR', 'P-REV'] as $pid) {
            $this->db->esegui('INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (?, ?, ?, ?, ?)', [$i++, 'Utente', $pid, strtolower($pid) . '@unical.it', $pid]);
        }
        // un account con l'email di un'altra persona ma NESSUNA persona collegata: l'email non dà permessi
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (20, 'Finto', 'Anna', 'anna.rossi@unical.it', NULL)");
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $this->persone = $c->get(PersonePubblicazioni::class);
    }

    /** Una richiesta nello stato indicato, rivolta alle voci indicate (le chiavi di Costanti::DESTINATARI). @param list<string> $voci */
    private function richiesta(string $stato, array $voci): int
    {
        $this->db->esegui("INSERT INTO pubblicazioni (utente_id, richiedente, titolo, stato) VALUES (3, 'Docente', 'Una richiesta', ?)", [$stato]);
        $id = (int) $this->db->valore('SELECT MAX(id) FROM pubblicazioni');
        foreach ($voci as $v) {
            $this->db->esegui("UPDATE pubblicazioni SET `$v` = 1 WHERE id = ?", [$id]);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    private function utente(int $id): array
    {
        return $this->db->riga('SELECT * FROM utenti WHERE id = ?', [$id]) ?? [];
    }

    public function testUnPrimoApprovatoreVuoleAlmenoUnaVoceValida(): void
    {
        $senza = $this->persone->aggiungi('approvatore', 'P-ANNA', 1);
        $this->assertFalse($senza->riuscito);
        $this->assertStringContainsString('almeno una voce', $senza->messaggio);
        $falsa = $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_pta', 'per_marziani']);
        $this->assertFalse($falsa->riuscito, 'una voce sconosciuta fa rifiutare tutto');
        $this->assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM pubblicazioni_persone'), 'nessuna riga scritta');

        $ok = $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_docenti', 'per_cittadinanza', 'per_docenti']);
        $this->assertTrue($ok->riuscito, $ok->messaggio);
        $this->assertSame('per_cittadinanza,per_docenti', $this->db->valore("SELECT destinatari FROM pubblicazioni_persone WHERE persona_id = 'P-ANNA'"), 'in ordine e senza doppioni');
        $this->assertSame(['per_cittadinanza', 'per_docenti'], $this->persone->elenco('approvatore')[0]['voci']);
    }

    public function testGliAltriRuoliNonHannoVoci(): void
    {
        foreach (['revisore', 'direttore', 'ufficio', 'conoscenza'] as $ruolo) {
            $esito = $this->persone->aggiungi($ruolo, 'P-DIR', 1, ['per_pta']);
            $this->assertTrue($esito->riuscito, "$ruolo: $esito->messaggio");
        }
        $this->assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM pubblicazioni_persone WHERE destinatari <> ''"), 'le voci contano solo per i primi approvatori');
        $this->assertFalse($this->persone->aggiungi('inoltro', 'P-DIR', 1)->riuscito, 'la lista «inoltro» non esiste più');
    }

    public function testCollegaCambiaLeVociEnonNeLasciaZero(): void
    {
        $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_cittadinanza']);
        $cambia = $this->persone->collega('P-ANNA', ['per_studenti', 'per_pta']);
        $this->assertTrue($cambia->riuscito, $cambia->messaggio);
        $this->assertSame('per_studenti,per_pta', $this->db->valore("SELECT destinatari FROM pubblicazioni_persone WHERE persona_id = 'P-ANNA'"), 'le voci vecchie non restano');

        $this->assertFalse($this->persone->collega('P-ANNA', [])->riuscito, 'senza voci no');
        $this->assertFalse($this->persone->collega('P-ANNA', ['per_pta', 'boh'])->riuscito, 'voce sconosciuta no');
        $this->assertFalse($this->persone->collega('P-BRUNO', ['per_pta'])->riuscito, 'chi non è tra i primi approvatori no');
        $this->assertSame('per_studenti,per_pta', $this->db->valore("SELECT destinatari FROM pubblicazioni_persone WHERE persona_id = 'P-ANNA'"), 'i rifiuti non hanno cambiato niente');
    }

    public function testLeVociScopertePartonoSoloDaChiHaUnAccount(): void
    {
        $this->assertCount(4, $this->persone->vociScoperte(), 'nessuno: tutte scoperte');
        $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_cittadinanza', 'per_studenti']);
        $this->persone->aggiungi('approvatore', 'P-SENZA', 1, ['per_docenti']); // senza account: non copre niente
        $this->assertSame(['per_docenti', 'per_pta'], $this->persone->vociScoperte());
        $this->persone->aggiungi('approvatore', 'P-BRUNO', 1, ['per_docenti', 'per_pta']);
        $this->assertSame([], $this->persone->vociScoperte());
    }

    public function testIPermessiGuardanoPersonaIdMaiLEmail(): void
    {
        $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_cittadinanza']);
        $this->persone->aggiungi('revisore', 'P-REV', 1);
        $this->persone->aggiungi('direttore', 'P-DIR', 1);
        $cittadinanza = ['per_cittadinanza' => 1, 'per_studenti' => 0, 'per_docenti' => 0, 'per_pta' => 0];
        $docenti = ['per_cittadinanza' => 0, 'per_docenti' => 1];

        $anna = $this->utente(1);
        $this->assertTrue($this->persone->eApprovatoreDi($anna, $cittadinanza));
        $this->assertFalse($this->persone->eApprovatoreDi($anna, $docenti), 'un primo approvatore di altre voci non decide questa richiesta');
        $this->assertTrue($this->persone->eInFlusso($anna));
        $this->assertFalse($this->persone->eDirettore($anna));
        $this->assertFalse($this->persone->eRevisore($anna));

        $this->assertTrue($this->persone->eRevisore($this->utente(4)));
        $this->assertTrue($this->persone->eDirettore($this->utente(3)));
        $this->assertTrue($this->persone->eInFlusso($this->utente(3)));
        $this->assertFalse($this->persone->eInFlusso($this->utente(2)), 'Bruno non è in nessuna lista');

        // l'account con l'email di Anna ma senza persona collegata non decide niente
        $finto = $this->utente(20);
        $this->assertFalse($this->persone->eApprovatoreDi($finto, $cittadinanza));
        $this->assertFalse($this->persone->eInFlusso($finto));
        $this->assertFalse($this->persone->eApprovatoreDi(null, $cittadinanza));
    }

    public function testNonSiToglieUnPrimoApprovanteSeUnaRichiestaResterebbeSenzaNessuno(): void
    {
        $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_cittadinanza']);
        $this->richiesta('da_approvare', ['per_cittadinanza']);

        $rifiuto = $this->persone->togli('approvatore', 'P-ANNA');
        $this->assertFalse($rifiuto->riuscito);
        $this->assertStringContainsString('1 richiesta', $rifiuto->messaggio);
        $this->assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM pubblicazioni_persone WHERE persona_id = 'P-ANNA'"), 'non è stata tolta');

        // con un altro primo approvatore collegato alla stessa voce si può
        $this->persone->aggiungi('approvatore', 'P-BRUNO', 1, ['per_cittadinanza', 'per_pta']);
        $this->assertTrue($this->persone->togli('approvatore', 'P-ANNA')->riuscito);
    }

    public function testNonSiTolgonoLeVociCheLasciereberoUnaRichiestaSenzaNessuno(): void
    {
        $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_cittadinanza', 'per_docenti']);
        $this->richiesta('da_approvare', ['per_docenti']);
        $this->richiesta('da_approvare', ['per_cittadinanza', 'per_docenti']); // due voci: ne resta una, ma nessuno è collegato a nessuna delle due dopo

        $this->assertFalse($this->persone->collega('P-ANNA', ['per_pta'])->riuscito, 'via Cittadinanza e Docenti: due richieste scoperte');
        $uno = $this->persone->collega('P-ANNA', ['per_cittadinanza']);
        $this->assertFalse($uno->riuscito, 'via Docenti: la richiesta solo Docenti resta scoperta');
        $this->assertStringContainsString('1 richiesta', $uno->messaggio);
        $this->assertSame('per_cittadinanza,per_docenti', $this->db->valore("SELECT destinatari FROM pubblicazioni_persone WHERE persona_id = 'P-ANNA'"), 'le voci non sono cambiate');

        // aggiungere voci, o toglierne di inutili, va bene
        $this->assertTrue($this->persone->collega('P-ANNA', ['per_docenti', 'per_pta'])->riuscito, 'tolta la Cittadinanza e aggiunto PTA: entrambe le richieste hanno ancora Docenti');
    }

    public function testUnaRichiestaGiaScopertaNonBloccaIlCambio(): void
    {
        // la richiesta è in attesa di un primo approvatore che nessuno con un account può essere: togliere chi non poteva decidere non peggiora niente
        $this->persone->aggiungi('approvatore', 'P-SENZA', 1, ['per_pta']);
        $this->richiesta('da_approvare', ['per_pta']);
        $this->assertTrue($this->persone->togli('approvatore', 'P-SENZA')->riuscito);
    }

    public function testNonSiTogliLUltimoRevisoreSeUnaRichiestaDaControllareAspetta(): void
    {
        $this->persone->aggiungi('revisore', 'P-REV', 1);
        $this->richiesta('da_rivedere', ['per_pta']);

        $rifiuto = $this->persone->togli('revisore', 'P-REV');
        $this->assertFalse($rifiuto->riuscito, 'una richiesta da controllare resterebbe senza nessuno');
        $this->assertStringContainsString('1 richiesta', $rifiuto->messaggio);
        $this->persone->aggiungi('revisore', 'P-DIR', 1); // un altro con un account
        $this->assertTrue($this->persone->togli('revisore', 'P-REV')->riuscito);
    }

    public function testChiControllaSiTogliSeLaRichiestaNonAspettaLui(): void
    {
        $this->persone->aggiungi('revisore', 'P-REV', 1);
        $this->richiesta('da_approvare', ['per_pta']); // è al primo passaggio: se non ci sarà più nessuno a controllare, il passaggio si salta
        $this->richiesta('da_decidere', ['per_pta']);
        $this->assertTrue($this->persone->togli('revisore', 'P-REV')->riuscito);
    }

    public function testIlDirettoreNonSiTogliSeQualcosaAspetta(): void
    {
        $this->persone->aggiungi('direttore', 'P-DIR', 1);
        $this->richiesta('da_approvare', ['per_pta']); // è al primo passaggio, ma dovrà arrivare a lui: il Direttore non si salta mai
        $rifiuto = $this->persone->togli('direttore', 'P-DIR');
        $this->assertFalse($rifiuto->riuscito);
        $this->assertStringContainsString('Direttore', $rifiuto->messaggio);

        $this->persone->aggiungi('direttore', 'P-BRUNO', 1);
        $this->assertTrue($this->persone->togli('direttore', 'P-DIR')->riuscito, 'ne resta uno con un account');
    }

    public function testSenzaRichiesteInAttesaSiTogliQualunquePersona(): void
    {
        $this->persone->aggiungi('direttore', 'P-DIR', 1);
        $this->persone->aggiungi('revisore', 'P-REV', 1);
        $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_pta']);
        $this->richiesta('ricevuta', ['per_pta']);
        $this->richiesta('respinta', ['per_pta']);
        foreach ([['direttore', 'P-DIR'], ['revisore', 'P-REV'], ['approvatore', 'P-ANNA']] as [$ruolo, $pid]) {
            $this->assertTrue($this->persone->togli($ruolo, $pid)->riuscito, $ruolo);
        }
        $this->assertSame(0, $this->persone->direttoriConAccount());
    }

    public function testIConteggiConAccount(): void
    {
        $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_pta']);
        $this->persone->aggiungi('approvatore', 'P-SENZA', 1, ['per_pta']);
        $this->persone->aggiungi('revisore', 'P-SENZA', 1);
        $this->persone->aggiungi('direttore', 'P-DIR', 1);
        $this->assertSame(1, $this->persone->approvatoriConAccount());
        $this->assertSame(0, $this->persone->revisoriConAccount());
        $this->assertSame(1, $this->persone->direttoriConAccount());
        $this->assertSame(1, PersonePubblicazioni::contaDirettoriConAccount($this->db));
    }

    public function testElencoEDestinatariPortanoLeVoci(): void
    {
        $this->persone->aggiungi('approvatore', 'P-ANNA', 1, ['per_studenti']);
        $this->persone->aggiungi('revisore', 'P-REV', 1);
        $this->assertSame(['per_studenti'], $this->persone->destinatari('approvatore')[0]['voci']);
        $this->assertSame([], $this->persone->destinatari('revisore')[0]['voci']);
        $avvisi = $this->persone->elenco('revisore')[0]['avvisi'];
        $this->assertSame([], $avvisi, 'chi controlla lavora nella pagina di approvazione: nessun avviso sull\'abilitazione');
        $this->persone->aggiungi('approvatore', 'P-SENZA', 1, ['per_pta']);
        $senza = array_values(array_filter($this->persone->elenco('approvatore'), static fn (array $p): bool => $p['persona_id'] === 'P-SENZA'))[0];
        $this->assertNotSame([], $senza['avvisi'], 'senza account: l\'avviso c\'è');
    }
}
