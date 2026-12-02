<?php

declare(strict_types=1);

namespace Tests\Unit\Portale;

use App\Auth\Pubblico;
use App\Portale\GuidePerRuolo;
use App\Portale\VisibilitaGuide;
use PHPUnit\Framework\TestCase;

/** Chi vede quale guida «Come si fa»: senza database, con i profili di App\Auth\Pubblico. */
final class VisibilitaGuideTest extends TestCase
{
    /** @param list<string> $profili @return list<string> */
    private static function viste(array $profili, bool $gestore = false): array
    {
        return array_keys(VisibilitaGuide::visibili(GuidePerRuolo::tutte(), $profili, $gestore));
    }

    public function testOgniGuidaHaLaSuaRegolaENessunaRegolaSenzaGuida(): void
    {
        $guide = array_keys(GuidePerRuolo::tutte());
        $regole = VisibilitaGuide::chiaviConRegola();
        sort($guide);
        sort($regole);
        // una guida senza regola resterebbe per i soli amministratori: va decisa per chi è
        $this->assertSame($guide, $regole);
    }

    public function testChiNonHaFattoLAccessoVedeSoloLeGuidePerScuoleEAziende(): void
    {
        $this->assertEqualsCanonicalizing(['scuola', 'elenco', 'azienda'], self::viste([Pubblico::ANONIMI]));
    }

    public function testLoStudenteVedeSoloLeGuideDegliStudenti(): void
    {
        $v = self::viste([Pubblico::REGISTRATI, Pubblico::STUDENTI]);
        $this->assertEqualsCanonicalizing(['studente', 'tutor', 'sos_studente'], $v);
    }

    public function testIlPtaVedeLeSueGuideEQuelleComuniAlPersonaleMaNonQuelleDeiDocentiEDegliStudenti(): void
    {
        $v = self::viste([Pubblico::REGISTRATI, Pubblico::PTA, Pubblico::PERSONALE]);
        foreach (['protocollo', 'referente', 'sos_referente', 'convenzioni_tesi', 'amministratore', 'pubblicazione', 'pubblicazioni', 'myforms'] as $k) {
            $this->assertContains($k, $v, $k);
        }
        foreach (['studente', 'tutor', 'sos_studente', 'docente', 'direttore', 'sos', 'scuola', 'azienda', 'elenco'] as $k) {
            $this->assertNotContains($k, $v, $k);
        }
    }

    public function testIlDocenteNonVedeLeGuideDelPta(): void
    {
        $v = self::viste([Pubblico::REGISTRATI, Pubblico::DOCENTI, Pubblico::PERSONALE]);
        foreach (['docente', 'direttore', 'sos', 'pubblicazione', 'approvazione'] as $k) {
            $this->assertContains($k, $v, $k);
        }
        foreach (['protocollo', 'referente', 'sos_referente', 'convenzioni_tesi', 'studente', 'azienda'] as $k) {
            $this->assertNotContains($k, $v, $k);
        }
    }

    public function testScuoleAziendeEdEsterniVedonoLeLoroGuideEBasta(): void
    {
        $scuola = self::viste([Pubblico::REGISTRATI, Pubblico::SCUOLE, Pubblico::ESTERNI]);
        $this->assertEqualsCanonicalizing(['scuola', 'elenco', 'azienda'], $scuola, 'un esterno che ha fatto l\'accesso vede le tre guide per gli esterni');
        $solo = self::viste([Pubblico::REGISTRATI, Pubblico::AZIENDE]);
        $this->assertSame(['azienda'], $solo);
        $this->assertSame(['scuola', 'elenco'], self::viste([Pubblico::REGISTRATI, Pubblico::SCUOLE]));
    }

    public function testChiHaPiuProfiliVedeLaSommaDelleGuide(): void
    {
        $v = self::viste([Pubblico::REGISTRATI, Pubblico::STUDENTI, Pubblico::DOCENTI, Pubblico::PERSONALE]);
        $this->assertContains('studente', $v);
        $this->assertContains('docente', $v);
        $this->assertNotContains('protocollo', $v);
    }

    public function testGliAmministratoriVedonoTutto(): void
    {
        $this->assertSame(array_keys(GuidePerRuolo::tutte()), self::viste([Pubblico::REGISTRATI], true));
    }

    public function testUnaGuidaSenzaRegolaOChePiuNonEsisteELaVedonoSoloGliAmministratori(): void
    {
        $this->assertSame([], VisibilitaGuide::profili('guida_nuova'));
        $this->assertFalse(VisibilitaGuide::puoVedere('guida_nuova', [Pubblico::REGISTRATI, Pubblico::PTA, Pubblico::PERSONALE], false));
        $this->assertTrue(VisibilitaGuide::puoVedere('guida_nuova', [Pubblico::REGISTRATI], true));
    }

    public function testIProfiliVengonoDaPubblicoENonSiConfondonoStudentiEPersonale(): void
    {
        // una persona con la matricola da studente e senza gruppi è «studenti», non «esterni»
        $studente = Pubblico::profiliUtente(['id' => 5, 'ruolo_id' => 3, 'matricola_studente' => '123456'], []);
        $this->assertEqualsCanonicalizing(['studente', 'tutor', 'sos_studente'], self::viste($studente));
        // nessun accesso: solo «anonimi», mai un profilo da utente
        $this->assertSame([Pubblico::ANONIMI], Pubblico::profiliUtente(null, []));
    }

    public function testEGestore(): void
    {
        $this->assertFalse(VisibilitaGuide::eGestore(null));
        $this->assertFalse(VisibilitaGuide::eGestore(['id' => 1, 'ruolo_id' => 3, 'ruoli_secondari' => '']));
        $this->assertTrue(VisibilitaGuide::eGestore(['id' => 1, 'ruolo_id' => 1]));
        $this->assertTrue(VisibilitaGuide::eGestore(['id' => 1, 'ruolo_id' => 2]));
        $this->assertTrue(VisibilitaGuide::eGestore(['id' => 1, 'ruolo_id' => 3, 'ruoli_secondari' => '4,1']));
        $this->assertFalse(VisibilitaGuide::eGestore(['id' => 1, 'ruolo_id' => 4, 'ruoli_secondari' => '3,12']));
        $this->assertFalse(VisibilitaGuide::eGestore(['ruolo_id' => 1]), 'senza id non è una persona collegata');
    }

    public function testPerChi(): void
    {
        $this->assertSame('Studenti', VisibilitaGuide::perChi('studente'));
        $this->assertSame('Personale tecnico amministrativo', VisibilitaGuide::perChi('protocollo'));
        $this->assertSame('Docenti e personale tecnico amministrativo', VisibilitaGuide::perChi('pubblicazione'));
        $this->assertSame('Scuole ed esterni', VisibilitaGuide::perChi('scuola'));
        $this->assertSame('Aziende ed esterni', VisibilitaGuide::perChi('azienda'));
        $this->assertSame('Amministratori', VisibilitaGuide::perChi('guida_nuova'));
        $this->assertTrue(VisibilitaGuide::ancheSenzaAccesso('azienda'));
        $this->assertFalse(VisibilitaGuide::ancheSenzaAccesso('studente'));
    }
}
