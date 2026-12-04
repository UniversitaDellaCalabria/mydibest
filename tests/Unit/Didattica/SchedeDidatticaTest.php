<?php

declare(strict_types=1);

namespace Tests\Unit\Didattica;

use App\Didattica\SchedeDidattica;
use PHPUnit\Framework\TestCase;

/**
 * didattica.php con una sola parte della Didattica: chi ha solo le pratiche non salva né esporta sedute e verbali, chi ha solo le sedute non
 * esporta le pratiche. Le schede consentite le calcola Permessi (vedi PermessiTest): qui si prova che cosa ne segue.
 */
final class SchedeDidatticaTest extends TestCase
{
    private const PRATICHE = ['pratiche', 'moduli', 'statistiche'];
    private const TUTTE = ['home', 'pratiche', 'sedute', 'moduli', 'ufficio', 'statistiche'];

    private static function pagina(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/admin/' . $file);
    }

    public function testChiHaSoloLePraticheNonSalvaNeEsportaLeSedute(): void
    {
        $s = new SchedeDidattica(self::PRATICHE);

        self::assertSame('pratiche', $s->scheda('sedute'), 'la scheda non consentita non si apre');
        self::assertSame('pratiche', $s->scheda(''));
        self::assertNotContains('sedute', $s->conAzioni(), 'le azioni delle sedute non si caricano');
        self::assertFalse($s->esportazioneAmmessa('sedute', true), 'né verbali né pratiche della seduta');
        self::assertTrue($s->esportazioneAmmessa('pratiche', false));
        self::assertTrue($s->esportazioneAmmessa('', false));
    }

    public function testLeAzioniDelleSeduteStannoSoloNellaSchedaSedute(): void
    {
        // è ciò che rende sufficiente non caricare i file delle schede non consentite («assegna_seduta» sta in didattica.php: la usano tutti e due)
        foreach (array_diff(SchedeDidattica::AZIONI_SEDUTE, ['assegna_seduta']) as $azione) {
            foreach (self::PRATICHE as $scheda) {
                self::assertStringNotContainsString("\$_POST['$azione']", self::pagina("didattica_$scheda.php"), "«{$azione}» in didattica_$scheda.php");
            }
        }
        self::assertStringContainsString("\$_POST['assegna_seduta']", self::pagina('didattica.php'));
    }

    public function testChiHaSoloLeSeduteNonEsportaLePraticheEFaSoloLeSueAzioni(): void
    {
        $s = new SchedeDidattica(['sedute']);

        self::assertSame('sedute', $s->scheda('pratiche'));
        self::assertSame(['sedute'], $s->conAzioni());
        self::assertFalse($s->esportazioneAmmessa('pratiche', true));
        self::assertFalse($s->esportazioneAmmessa('moduli', true));
        self::assertFalse($s->esportazioneAmmessa('', false), 'senza una seduta sua non esce l\'elenco delle pratiche');
        self::assertFalse($s->esportazioneAmmessa('sedute', false), 'la seduta di un altro consiglio o di un altro organo');
        self::assertTrue($s->esportazioneAmmessa('sedute', true));
        self::assertTrue($s->invioAmmesso(['csrf_token', 'salva_seduta']));
        self::assertTrue($s->invioAmmesso(['assegna_seduta', 'ids']));
        foreach (['stato_pratica', 'elimina_modulo', 'salva_modulo', 'salva_consiglio', 'crea_sportello'] as $altra) {
            self::assertFalse($s->invioAmmesso(['csrf_token', $altra]), $altra);
        }
    }

    public function testChiHaPraticheESeduteHaEntrambeMaLeSeduteSoloQuelleCheVede(): void
    {
        $s = new SchedeDidattica(array_merge(self::PRATICHE, ['sedute']));

        self::assertTrue($s->invioAmmesso(['stato_pratica']));
        self::assertTrue($s->esportazioneAmmessa('pratiche', false));
        self::assertFalse($s->esportazioneAmmessa('sedute', false));
        self::assertTrue($s->esportazioneAmmessa('sedute', true));
    }

    public function testChiHaTuttaLaDidatticaNonCambia(): void
    {
        $s = new SchedeDidattica(self::TUTTE);

        self::assertSame('home', $s->scheda(''));
        self::assertSame(self::TUTTE, $s->conAzioni());
        self::assertTrue($s->esportazioneAmmessa('', false));
        self::assertTrue($s->esportazioneAmmessa('sedute', true));
    }

    public function testLaPaginaUsaQuestoElencoPerAzioniEdEsportazioni(): void
    {
        $src = self::pagina('didattica.php');

        self::assertStringContainsString('new \App\Didattica\SchedeDidattica($schede_didattica)', $src);
        self::assertStringContainsString('foreach ($schede->conAzioni() as $scheda) require', $src);
        self::assertStringContainsString('!$schede->invioAmmesso(array_keys($_POST))', $src);
        self::assertSame(2, substr_count($src, '$schede->esportazioneAmmessa('), 'PDF/CSV ed Excel/Word');
        self::assertStringContainsString("isset(\$_GET['esporta']) && \$tab_chiesta !== '' && !\$schede->ha(\$tab_chiesta)", $src);
    }
}
