<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Portale\AppartenenzeVisitatore;
use App\Portale\Visitatore;
use App\Risorse\PermessiRisorsa;

/** Chi gestisce una risorsa (App\Risorse\PermessiRisorsa): amministratore, gestore dell'area, referente; tutti gli altri no. */
final class PermessiRisorsaTest extends GestisciRisorsaBase
{
    private function permessi(): PermessiRisorsa
    {
        return $this->c->get(PermessiRisorsa::class);
    }

    public function testLAmministratoreGestisceTutto(): void
    {
        $admin = $this->utente(1);
        foreach (['Microscopio', 'Laser', 'Aula magna'] as $n) {
            self::assertTrue($this->permessi()->puoGestire($admin, $this->riga($n)), $n);
        }
    }

    public function testIlGestoreDellAreaGestisceLeRisorseDellaSuaAreaEBasta(): void
    {
        $gino = $this->utente(2);

        self::assertTrue($this->permessi()->puoGestire($gino, $this->riga('Microscopio')));
        self::assertTrue($this->permessi()->puoGestire($gino, $this->riga('Laser')), 'anche se non ne è referente');
        self::assertFalse($this->permessi()->puoGestire($gino, $this->riga('Aula magna')), 'l\'altra area è di Gea');
        self::assertTrue($this->permessi()->puoGestire($this->utente(5), $this->riga('Aula magna')));
    }

    public function testIlReferenteGestisceLaSuaRisorsaAncheSenzaPoterApprovare(): void
    {
        $rita = $this->utente(3);

        self::assertTrue($this->permessi()->puoGestire($rita, $this->riga('Microscopio')), 'puo_approvare = 0: approvare è un permesso in più, gestire no');
        self::assertFalse($this->permessi()->puoGestire($rita, $this->riga('Laser')), 'è referente solo del microscopio');
        self::assertFalse($this->permessi()->puoGestire($rita, $this->riga('Aula magna')));
    }

    public function testChiNonGestisceNonPuo(): void
    {
        $ugo = $this->utente(4);
        foreach (['Microscopio', 'Laser', 'Aula magna'] as $n) {
            self::assertFalse($this->permessi()->puoGestire($ugo, $this->riga($n)), $n);
        }
        self::assertFalse($this->permessi()->puoGestire(null, $this->riga('Microscopio')), 'non collegato');
        self::assertFalse($this->permessi()->puoGestire(['nome' => 'senza id'], $this->riga('Microscopio')));
        self::assertFalse($this->permessi()->puoGestire($this->utente(1), ['pagina_id' => 1]), 'una risorsa senza id non è una risorsa');
    }

    public function testUnaEmailScrittaAManoENonConfermataNonDaIlPermessoDelReferente(): void
    {
        $this->db->esegui('UPDATE utenti SET email_personalizzata = 1, email_verificata_il = NULL WHERE id = 3');

        self::assertFalse($this->permessi()->puoGestire($this->utente(3), $this->riga('Microscopio')));

        $this->db->esegui("UPDATE utenti SET email_verificata_il = '2026-12-01 10:00:00' WHERE id = 3");
        self::assertTrue($this->permessi()->puoGestire($this->utente(3), $this->riga('Microscopio')), 'confermata: vale');
    }

    public function testChiHaIlModuloInteroDeiCalendariGestisceTutteLeAree(): void
    {
        $dario = $this->utente(6);
        $this->db->esegui("INSERT INTO abilitazioni_ambito (utente_id, tipo, pagina_id) VALUES (6, 'modulo_calendari', 0)");

        foreach (['Microscopio', 'Laser', 'Aula magna'] as $n) {
            self::assertTrue($this->permessi()->puoGestire($dario, $this->riga($n)), "$n: le stesse due strade del pannello (Permessi::gestoreArea)");
        }
        self::assertFalse($this->permessi()->puoGestire($this->utente(4), $this->riga('Laser')), 'un altro, senza il modulo, no');
    }

    public function testRisorseGestibiliSonoLUnioneSenzaDoppioni(): void
    {
        // Gino gestisce l'area 1 e, in più, è referente del microscopio: il microscopio compare una volta sola, con tutti e due i motivi
        $this->db->esegui("INSERT INTO risorse_responsabili (risorsa_id, persona_id, nominativo, email) VALUES (?, 'P-GINO', 'Gino Gestore', 'gestore@x.it')", [$this->ris['Microscopio']]);

        $gino = $this->permessi()->risorseGestibili($this->utente(2));

        self::assertSame(['Laser', 'Microscopio'], array_column($gino, 'nome'), 'in ordine di risorsa, una volta ciascuna');
        $per = array_column($gino, 'come', 'nome');
        self::assertSame(['referente', 'gestore'], $per['Microscopio']);
        self::assertSame(['gestore'], $per['Laser']);
        self::assertSame('Laboratori', $gino[0]['area_titolo']);

        self::assertSame(['Microscopio'], array_column($this->permessi()->risorseGestibili($this->utente(3)), 'nome'), 'Rita: solo la sua');
        self::assertSame([], $this->permessi()->risorseGestibili($this->utente(4)));
        self::assertSame([], $this->permessi()->risorseGestibili(null));
        $admin = $this->permessi()->risorseGestibili($this->utente(1));
        self::assertCount(3, $admin);
        self::assertSame(['amministratore'], $admin[0]['come']);
    }

    public function testGestisceAlmenoUnaEIlSiDellaTesseraEDellaVoceDiMenu(): void
    {
        self::assertTrue($this->permessi()->gestisceAlmenoUna($this->utente(3)), 'Rita: referente');
        self::assertTrue($this->permessi()->gestisceAlmenoUna($this->utente(2)), "Gino: gestore di un'area, non referente di niente");
        self::assertTrue($this->permessi()->gestisceAlmenoUna($this->utente(5)), "Gea: gestore dell'altra area");
        self::assertTrue($this->permessi()->gestisceAlmenoUna($this->utente(1)), "l'amministratore");
        self::assertFalse($this->permessi()->gestisceAlmenoUna($this->utente(4)), 'Ugo no');
        self::assertFalse($this->permessi()->gestisceAlmenoUna(null));
        // coerente con risorseGestibili: chi ha almeno una risorsa in elenco ha il sì, e viceversa
        foreach ([1, 2, 3, 4, 5, 6] as $uid) {
            self::assertSame($this->permessi()->risorseGestibili($this->utente($uid)) !== [], $this->permessi()->gestisceAlmenoUna($this->utente($uid)), "utente $uid");
        }
        // un'area senza risorse non dà niente a chi la gestisce
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo, gestore_utente_id) VALUES (3, 'vuota', 'Vuota', 6)");
        self::assertFalse($this->permessi()->gestisceAlmenoUna($this->utente(6)), "Dario gestisce un'area senza risorse");
    }

    public function testLaVoceMenuLeMieRisorseCompareAncheAlGestoreDellAreaNonReferente(): void
    {
        $menu = new AppartenenzeVisitatore($this->db, $this->permessi());
        $vede = static fn (AppartenenzeVisitatore $m, string $email): bool => $m->vede(new Visitatore(true, 5, [], $email), AppartenenzeVisitatore::RESPONSABILI_RISORSE);

        self::assertTrue($vede($menu, 'rita@x.it'), 'referente');
        self::assertTrue($vede($menu, 'gestore@x.it'), "gestore dell'area: prima non la vedeva");
        self::assertFalse($vede($menu, 'ugo@x.it'), 'chi non gestisce niente no');
        self::assertFalse($vede($menu, 'sconosciuto@x.it'));
        self::assertFalse($vede(new AppartenenzeVisitatore($this->db), 'gestore@x.it'), 'senza PermessiRisorsa vale solo la regola dei referenti, come prima');
    }
}
