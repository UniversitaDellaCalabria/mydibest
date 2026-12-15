<?php

declare(strict_types=1);

namespace Tests\Unit\Pubblicazioni;

use App\Pubblicazioni\ApprovazionePubblicazioni;
use App\Pubblicazioni\Costanti;
use App\Pubblicazioni\PersonePubblicazioni;
use App\Pubblicazioni\ServizioPubblicazioni;
use PHPUnit\Framework\TestCase;

/**
 * Chi può approvare (solo l'account collegato alla persona), lo stato con cui nasce la richiesta, il motivo obbligatorio, gli stati e le liste del flusso a due passaggi (v179),
 * le voci degli informati all'invio (collegati, scoperte, erroreVoci). Senza database.
 */
final class ApprovazioneRegoleTest extends TestCase
{
    public function testPuoApprovareChiHaUnAccountCollegatoAUnaPersonaDellaLista(): void
    {
        $approvatori = ['P-100', 'P-200'];
        $this->assertTrue(PersonePubblicazioni::collegata(['id' => 7, 'persona_id' => 'P-200'], $approvatori), 'account collegato a una persona della lista');
        $this->assertFalse(PersonePubblicazioni::collegata(['id' => 8, 'persona_id' => 'P-999'], $approvatori), 'account collegato a un\'altra persona');
        $this->assertFalse(PersonePubblicazioni::collegata(['id' => 9, 'persona_id' => null], $approvatori), 'account non collegato a nessuna persona');
        $this->assertFalse(PersonePubblicazioni::collegata(['id' => 9, 'persona_id' => ''], $approvatori), 'persona_id vuoto non vale mai');
        $this->assertFalse(PersonePubblicazioni::collegata(['id' => 9], $approvatori));
        $this->assertFalse(PersonePubblicazioni::collegata(null, $approvatori), 'senza accesso');
        $this->assertFalse(PersonePubblicazioni::collegata(['persona_id' => 'P-100'], $approvatori), 'senza id utente');
        $this->assertFalse(PersonePubblicazioni::collegata(['id' => 7, 'persona_id' => 'P-100'], []), 'lista vuota: nessuno approva');
    }

    public function testUnaSolaEmailNonDaIlPermesso(): void
    {
        // l'email dell'account (anche se è proprio quella dell'approvatore) non conta: si guarda solo persona_id
        $this->assertFalse(PersonePubblicazioni::collegata(['id' => 7, 'persona_id' => null, 'email' => 'direttore@unical.it', 'email_personalizzata' => 1], ['P-100']));
    }

    public function testApprovazioneSpentaOSenzaDirettoreLaRichiestaNasceRicevuta(): void
    {
        $this->assertSame('ricevuta', ServizioPubblicazioni::statoPer(false, 3), 'approvazione spenta: come prima');
        $this->assertSame('ricevuta', ServizioPubblicazioni::statoPer(true, 0), 'accesa ma nessun Direttore con account: non resta in attesa di nessuno');
        $this->assertSame('ricevuta', ServizioPubblicazioni::statoPer(false, 0));
        // accesa e con un Direttore: aspetta il passaggio giusto (chi controlla, poi il Direttore)
        $this->assertSame('da_decidere', ServizioPubblicazioni::statoPer(true, 1), 'nessuno che controlla: va dal Direttore');
        $this->assertSame('da_rivedere', ServizioPubblicazioni::statoPer(true, 1, true), 'subito a chi controlla');
        $this->assertSame('ricevuta', ServizioPubblicazioni::statoPer(false, 1, true), 'approvazione spenta: i passaggi non contano');
        $this->assertSame('ricevuta', ServizioPubblicazioni::statoPer(true, 0, true), 'il Direttore non si salta: senza Direttore con account niente flusso');
    }

    public function testDopoUnPassaggioSiVaAlProssimoCheHaQualcuno(): void
    {
        $this->assertSame('da_rivedere', ApprovazionePubblicazioni::statoDopo(null, true));
        $this->assertSame('da_decidere', ApprovazionePubblicazioni::statoDopo(null, false), 'nessuno controlla: al Direttore');
        $this->assertSame('da_decidere', ApprovazionePubblicazioni::statoDopo('da_rivedere', true));
        $this->assertSame('ricevuta', ApprovazionePubblicazioni::statoDopo('da_decidere', true), 'il Direttore è ultimo');
    }

    public function testRespingereVuoleUnMotivoDiAlMassimoMilleCaratteri(): void
    {
        $this->assertNotNull(ApprovazionePubblicazioni::erroreMotivo(''));
        $this->assertNotNull(ApprovazionePubblicazioni::erroreMotivo("  \n  "), 'solo spazi = vuoto');
        $this->assertNull(ApprovazionePubblicazioni::erroreMotivo('Manca la locandina definitiva.'));
        $this->assertNull(ApprovazionePubblicazioni::erroreMotivo(str_repeat('è', Costanti::MAX_MOTIVO)), 'mille caratteri vanno bene (si contano i caratteri, non i byte)');
        $this->assertStringContainsString('troppo lungo', (string) ApprovazionePubblicazioni::erroreMotivo(str_repeat('a', Costanti::MAX_MOTIVO + 1)));
        $this->assertSame(1000, Costanti::MAX_MOTIVO);
    }

    public function testGliStatiNuoviEdIlNomeDiRicevuta(): void
    {
        $stati = array_keys(Costanti::STATI);
        $this->assertSame(['da_rivedere', 'da_decidere'], array_slice($stati, 0, 2), 'i due passaggi vengono prima di «Approvata»');
        $this->assertSame(Costanti::STATI_DI_ATTESA, array_slice($stati, 0, 2));
        $this->assertArrayNotHasKey('da_approvare', Costanti::STATI, 'il primo approvatore non c\'è più');
        $this->assertSame('Da controllare', Costanti::STATI['da_rivedere']);
        $this->assertSame('In attesa del Direttore', Costanti::STATI['da_decidere']);
        $this->assertSame('Approvata', Costanti::STATI['ricevuta'], 'lo stato di sempre si legge «Approvata»: le richieste di prima valgono come approvate');
        $this->assertArrayNotHasKey('da_inoltrare', Costanti::STATI, 'l\'inoltro non c\'è più');
        foreach (Costanti::STATI_DI_ATTESA as $s) {
            $this->assertLessThanOrEqual(12, strlen($s), 'pubblicazioni.stato è VARCHAR(12): la colonna non si allarga');
        }
        $this->assertSame(['revisore', 'approvatore', 'direttore', 'ufficio', 'conoscenza'], array_keys(Costanti::RUOLI_PERSONE), 'nell\'ordine del flusso');
        $this->assertSame('Informati all\'invio', Costanti::RUOLI_PERSONE['approvatore']);
        foreach (array_keys(Costanti::RUOLI_PERSONE) as $r) {
            $this->assertLessThanOrEqual(12, strlen($r), 'pubblicazioni_persone.ruolo è VARCHAR(12)');
        }
    }

    public function testGliInformatiVedonoSoloLeRichiesteConUnaLoroVoce(): void
    {
        $persone = [
            ['persona_id' => 'P-CIT', 'destinatari' => 'per_cittadinanza'],
            ['persona_id' => 'P-DOC', 'destinatari' => ['per_docenti', 'per_pta']],
            ['persona_id' => 'P-TUTTO', 'destinatari' => 'per_cittadinanza,per_studenti,per_docenti,per_pta'],
            ['persona_id' => 'P-VUOTO', 'destinatari' => ''],
        ];
        $ids = static fn (array $r): array => array_column(PersonePubblicazioni::collegati($persone, $r), 'persona_id');
        $this->assertSame(['P-CIT', 'P-TUTTO'], $ids(['per_cittadinanza' => 1, 'per_studenti' => 0, 'per_docenti' => 0, 'per_pta' => 0]), 'solo Cittadinanza');
        $this->assertSame(['P-CIT', 'P-DOC', 'P-TUTTO'], $ids(['per_cittadinanza' => '1', 'per_docenti' => '1']), 'due voci: basta una in comune');
        $this->assertSame(['P-DOC', 'P-TUTTO'], $ids(['per_pta' => 1]));
        $this->assertSame(['P-TUTTO'], $ids(['per_studenti' => 1]));
        $this->assertSame([], $ids([]), 'una richiesta senza voci non ha nessun collegato');
        $this->assertSame([], PersonePubblicazioni::collegati([], ['per_pta' => 1]));
    }

    public function testLeVociScopertePerLeQualiNonCeNessunInformato(): void
    {
        $this->assertSame(['per_cittadinanza', 'per_studenti', 'per_docenti', 'per_pta'], PersonePubblicazioni::scoperte([]), 'senza nessuno sono tutte scoperte');
        $this->assertSame(['per_pta'], PersonePubblicazioni::scoperte([
            ['destinatari' => 'per_cittadinanza,per_studenti'], ['destinatari' => ['per_docenti']],
        ]));
        $this->assertSame([], PersonePubblicazioni::scoperte([['destinatari' => 'per_cittadinanza,per_studenti,per_docenti,per_pta']]));
    }

    public function testLeVociSiLeggonoEControllano(): void
    {
        $this->assertSame(['per_docenti', 'per_pta'], PersonePubblicazioni::voci('per_pta, per_docenti,per_pta,sconosciuta'), 'in ordine, senza doppioni, le sconosciute ignorate');
        $this->assertSame([], PersonePubblicazioni::voci(''));
        $this->assertSame(['Cittadinanza', 'Docenti'], PersonePubblicazioni::nomiVoci(['per_cittadinanza', 'per_docenti']));
        $this->assertNull(PersonePubblicazioni::erroreVoci(['per_pta']));
        $this->assertNull(PersonePubblicazioni::erroreVoci(['per_cittadinanza', 'per_pta']));
        $this->assertStringContainsString('almeno una voce', (string) PersonePubblicazioni::erroreVoci([]), 'un informato ha sempre almeno una voce');
        $this->assertStringContainsString('non esiste', (string) PersonePubblicazioni::erroreVoci(['per_pta', 'per_marziani']), 'una voce sconosciuta si rifiuta, non si scarta in silenzio');
        $this->assertNotNull(PersonePubblicazioni::erroreVoci(['']), 'una voce vuota non è una voce');
    }

    public function testLeRegoleConIRuoliGiaLettiSonoQuelleDiSempre(): void
    {
        $informato = ['informato' => true, 'revisore' => false, 'direttore' => false, 'voci' => ['per_cittadinanza']];
        $revisore = ['informato' => false, 'revisore' => true, 'direttore' => false, 'voci' => []];
        $direttore = ['informato' => false, 'revisore' => false, 'direttore' => true, 'voci' => []];
        $nessuno = ['informato' => false, 'revisore' => false, 'direttore' => false, 'voci' => []];
        $richiesta = static fn (string $stato, array $voci = ['per_cittadinanza' => 1]): array => ['stato' => $stato, 'origine' => 'form'] + $voci;

        foreach (['da_approvare', 'da_rivedere', 'da_decidere'] as $stato) {
            $this->assertFalse(ApprovazionePubblicazioni::puoDecidereCon($informato, $richiesta($stato)), 'chi è informato non decide mai');
        }
        $this->assertTrue(ApprovazionePubblicazioni::puoDecidereCon($revisore, $richiesta('da_rivedere')));
        $this->assertFalse(ApprovazionePubblicazioni::puoDecidereCon($revisore, $richiesta('da_decidere')));
        $this->assertTrue(ApprovazionePubblicazioni::puoDecidereCon($direttore, $richiesta('da_decidere')));
        $this->assertFalse(ApprovazionePubblicazioni::puoDecidereCon($direttore, $richiesta('ricevuta')), 'una richiesta non in attesa non si decide');
        $this->assertFalse(ApprovazionePubblicazioni::puoDecidereCon($nessuno, $richiesta('da_decidere')));

        $this->assertTrue(PersonePubblicazioni::inFlussoCon($revisore));
        $this->assertFalse(PersonePubblicazioni::inFlussoCon($nessuno));
        $this->assertFalse(PersonePubblicazioni::inFlussoCon($informato), 'legge, ma non è nel flusso');
        $this->assertTrue(PersonePubblicazioni::leggibileCon($direttore, $richiesta('ricevuta')), 'il Direttore legge anche le decise');
        $this->assertTrue(PersonePubblicazioni::leggibileCon($informato, $richiesta('ricevuta')));
        $this->assertFalse(PersonePubblicazioni::leggibileCon($informato, $richiesta('ricevuta', ['per_pta' => 1])), 'non le voci degli altri');
        $this->assertFalse(PersonePubblicazioni::leggibileCon($direttore, ['stato' => 'ricevuta', 'origine' => 'manuale']), 'le righe a mano non passano dall\'approvazione');
    }

    public function testIlPrimoOkSiLeggeSoloNelleRichiesteCheLHannoAvuto(): void
    {
        $passi = static fn (array $p): array => array_column(ApprovazionePubblicazioni::esiti($p), 'esito', 'passo');
        $this->assertSame(['da_rivedere' => 'attesa', 'da_decidere' => 'da_fare'], $passi(['stato' => 'da_rivedere']), 'una richiesta di adesso: due passaggi');
        $this->assertSame(['da_approvare' => 'fatto', 'da_rivedere' => 'attesa', 'da_decidere' => 'da_fare'], $passi(['stato' => 'da_rivedere', 'primo_il' => '2026-12-01 09:00:00']));
        $respinta = ['stato' => 'respinta', 'decisa_il' => '2026-12-01 09:00:00', 'respinta_fase' => 'da_approvare'];
        $this->assertSame(['da_approvare' => 'non_fatto', 'da_rivedere' => 'non_fatto', 'da_decidere' => 'non_fatto'], $passi($respinta), 'respinta dal primo approvatore di allora');
        $this->assertSame('da_approvare', ApprovazionePubblicazioni::passaggioDelRifiuto($respinta));
    }
}
