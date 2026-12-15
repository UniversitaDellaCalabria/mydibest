<?php

declare(strict_types=1);

namespace Tests\Unit\Portale;

use App\Portale\GuidePerRuolo;
use App\Pubblicazioni\ConfigurazioneCampi;
use App\Pubblicazioni\ImpostazioniPubblicazioni;
use PHPUnit\Framework\TestCase;

/**
 * Le guide della richiesta di pubblicazione e del modulo Amministrazione (passo AM6), senza database: valgono i valori di partenza delle
 * impostazioni e dei campi (con il database li leggono da ImpostazioniPubblicazioni e ConfigurazioneCampi, provato in strumenti/prove/oop/amministrazione.php).
 */
final class GuidePubblicazioniTest extends TestCase
{
    /** @param array<string, mixed> $guida */
    private static function testo(array $guida): string
    {
        $t = (string) $guida['in_breve'];
        foreach ($guida['sezioni'] as $s) {
            $t .= ' ' . $s['titolo'] . ' ' . implode(' ', $s['passi']) . ' ' . ($s['nota'] ?? '');
        }

        return strip_tags($t);
    }

    public function testCiSonoLeTreGuideDelleRichiesteEDellAmministrazione(): void
    {
        $guide = GuidePerRuolo::tutte();
        foreach (['pubblicazione', 'pubblicazioni', 'amministrazione'] as $k) {
            $this->assertArrayHasKey($k, $guide);
            $this->assertNotSame([], $guide[$k]['sezioni']);
            foreach ($guide[$k]['sezioni'] as $s) {
                $this->assertNotSame([], $s['passi'], $guide[$k]['titolo'] . ': ' . $s['titolo']);
            }
        }
        $this->assertSame('#0e7490', $guide['amministrazione']['colore']);
    }

    public function testLaGuidaDiChiInviaNonHaNumeriScrittiAMano(): void
    {
        $t = self::testo(GuidePerRuolo::tutte()['pubblicazione']);
        $in = ImpostazioniPubblicazioni::INIZIALI;
        $this->assertStringContainsString('docenti e personale', $t);
        $this->assertStringContainsString(ImpostazioniPubblicazioni::inParole($in['chi_puo_inviare']), $t);
        $this->assertStringContainsString($in['max_sottotitolo'] . ' caratteri', $t);
        $this->assertStringNotContainsString('Breve descrizione', $t);
        $this->assertStringContainsString($in['max_contenuto'] . ' caratteri', $t);
        $this->assertStringContainsString('fino a ' . $in['max_allegati'] . ' file', $t);
        // ogni passo visibile ha la sua riga: il primo e il riepilogo ci sono sempre
        $passi = ConfigurazioneCampi::predefinita()->passiVisibili();
        $this->assertStringContainsString('Compili una richiesta guidata in sette passi', $t);
        $this->assertCount(count($passi), GuidePerRuolo::tutte()['pubblicazione']['sezioni'][1]['passi']);
    }

    public function testLaGuidaDiChiGestisceParlaDelModuloAmministrazione(): void
    {
        $t = self::testo(GuidePerRuolo::tutte()['pubblicazioni']);
        $this->assertStringNotContainsString('modulo a sé', $t);
        // chi abilita: la pagina «Chi gestisce cosa» con le spunte, non più «Utenti» e i «Moduli interi» né il gruppo Gestori
        $this->assertStringNotContainsString('Moduli interi', $t);
        foreach (['modulo Amministrazione', 'Chi gestisce cosa', 'Tutto il modulo', 'Richieste di pubblicazione', 'Impostazioni','Campi e colonne', 'Torna all’originale', 'Torna alle intestazioni originali', 'nasconderlo'] as $parola) {
            $this->assertStringContainsString($parola, $t, $parola);
        }
        // le colonne da completare arrivano da ConfigurazioneCampi: C ed F, con chi le cura
        $this->assertStringContainsString('C · Altri referenti', $t);
        $this->assertStringContainsString('A cura di Gianni Giglio', $t);
    }

    public function testLaGuidaDiChiApprovaELeColonneDiOgnuno(): void
    {
        $guide = GuidePerRuolo::tutte();
        $t = self::testo($guide['approvazione']);
        // una parte per ognuno dei due passaggi (chi controlla, Direttore) e una per chi la riceve per conoscenza
        foreach (['Se la ricevi per conoscenza', 'Chi controlla', 'Il Direttore', 'Approva', 'Respingi', 'motivo', 'Basta una persona sola', 'Decise di recente', 'Salva e approva', 'I file non si cambiano', 'Approva e manda all’ufficio'] as $parola) {
            $this->assertStringContainsString($parola, $t, $parola);
        }
        // dell'inoltro agli operatori non c'è più niente, in nessuna guida
        foreach (['pubblicazione', 'pubblicazioni', 'approvazione', 'amministrazione'] as $k) {
            $testo = self::testo($guide[$k]);
            foreach (['rimo approvatore', 'rimi approvatori', 'Chi inoltra', 'Inoltra agli operatori', 'da inoltrare', 'non saranno modificate'] as $vecchio) {
                $this->assertStringNotContainsString($vecchio, $testo, $k . ': ' . $vecchio);
            }
        }
        // la copertina per i social la fa il portale anche con la locandina PDF
        $this->assertStringNotContainsString('con la locandina PDF va caricata', self::testo($guide['pubblicazione']));
        $this->assertStringContainsString('anche se è un PDF', self::testo($guide['pubblicazione']));
        // le cinque liste, nell'ordine del giro
        $g5 = self::testo($guide['pubblicazioni']);
        foreach (['Informati all’invio', 'Chi controlla e corregge', 'Approvazione finale (Direttore)', 'Chi lavora', 'Chi è informato', 'non i file'] as $parola) {
            $this->assertStringContainsString($parola, $g5, $parola);
        }
        $g = self::testo($guide['pubblicazioni']);
        foreach (['Ognuno modifica solo le sue colonne', 'Chi compila cosa', 'In attesa di approvazione', 'copia parziale', 'locandina'] as $parola) {
            $this->assertStringContainsString($parola, $g, $parola);
        }
        $this->assertStringNotContainsString('Tutti gli abilitati possono modificare tutte le colonne', $g);
        // di partenza l'approvazione è spenta: la guida di chi chiede non promette un passaggio che non c'è
        $this->assertStringNotContainsString('In attesa di approvazione', self::testo($guide['pubblicazione']));
    }

    public function testLaGuidaDelModuloDiceCosaE(): void
    {
        $t = self::testo(GuidePerRuolo::tutte()['amministrazione']);
        foreach (['Cosa devo fare', 'Modulistica amministrativa', 'procedure online', 'Chi abilita cosa', 'Richieste di pubblicazione'] as $parola) {
            $this->assertStringContainsString($parola, $t, $parola);
        }
    }
}
