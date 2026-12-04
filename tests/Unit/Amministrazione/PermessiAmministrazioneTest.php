<?php

declare(strict_types=1);

namespace Tests\Unit\Amministrazione;

use App\Amministrazione\PermessiAmministrazione;
use PHPUnit\Framework\TestCase;

/** La regola di chi entra nel modulo Amministrazione (senza database): amministratore, solo richieste di pubblicazione, tutto il modulo, nessuno. */
final class PermessiAmministrazioneTest extends TestCase
{
    private const ADMIN = ['id' => 1, 'ruolo_id' => 1, 'ruoli_secondari' => ''];
    private const SENZA = ['id' => 5, 'ruolo_id' => 4, 'ruoli_secondari' => ''];

    private const MODULO_TUTTO = [['tipo' => 'modulo_amministrazione', 'pagina_id' => 0]];
    private const MODULO_RICHIESTE = [['tipo' => 'modulo_pubblicazioni', 'pagina_id' => 0]];

    private const TUTTO = ['tutto' => true, 'pubblicazioni' => true, 'modulistica' => true, 'sos' => true];
    private const NIENTE = ['tutto' => false, 'pubblicazioni' => false, 'modulistica' => false, 'sos' => false];

    public function testAmministratoreHaTutto(): void
    {
        self::assertSame(self::TUTTO, PermessiAmministrazione::valuta(self::ADMIN, []));
        // anche con il ruolo secondario «1», come in tutto il portale
        self::assertSame(self::TUTTO, PermessiAmministrazione::valuta(['id' => 9, 'ruolo_id' => 5, 'ruoli_secondari' => '6,1'], []));
    }

    public function testSoloRichiesteDiPubblicazioneNonHaTuttoIlModulo(): void
    {
        self::assertSame(['tutto' => false, 'pubblicazioni' => true, 'modulistica' => false, 'sos' => false], PermessiAmministrazione::valuta(self::SENZA, self::MODULO_RICHIESTE));
    }

    public function testSoloAmministrazioneHaTuttoEQuindiAncheLeRichieste(): void
    {
        self::assertSame(self::TUTTO, PermessiAmministrazione::valuta(self::SENZA, self::MODULO_TUTTO));
        // entrambe le abilitazioni: come tutto il modulo
        self::assertSame(self::TUTTO, PermessiAmministrazione::valuta(self::SENZA, [...self::MODULO_RICHIESTE, ...self::MODULO_TUTTO]));
    }

    /** Le due parti concesse da sole: ognuna apre la sua, non il resto del modulo e non l'altra. */
    public function testModulisticaESosSonoPartiSeparate(): void
    {
        $modulistica = [['tipo' => 'amm_modulistica', 'pagina_id' => 0]];
        $sos = [['tipo' => 'amm_sos', 'pagina_id' => 0]];
        self::assertSame(['tutto' => false, 'pubblicazioni' => false, 'modulistica' => true, 'sos' => false], PermessiAmministrazione::valuta(self::SENZA, $modulistica));
        self::assertSame(['tutto' => false, 'pubblicazioni' => false, 'modulistica' => false, 'sos' => true], PermessiAmministrazione::valuta(self::SENZA, $sos));
        // legate a un'area non valgono
        self::assertSame(self::NIENTE, PermessiAmministrazione::valuta(self::SENZA, [['tipo' => 'amm_modulistica', 'pagina_id' => 12], ['tipo' => 'amm_sos', 'pagina_id' => 12]]));
    }

    public function testNessunoNonHaNiente(): void
    {
        self::assertSame(self::NIENTE, PermessiAmministrazione::valuta(self::SENZA, []));
        // altri moduli non bastano: sono cose diverse
        self::assertSame(self::NIENTE, PermessiAmministrazione::valuta(self::SENZA, [['tipo' => 'modulo_forms', 'pagina_id' => 0], ['tipo' => 'modulo_didattica', 'pagina_id' => 0]]));
        // senza persona (o senza id) niente
        self::assertSame(self::NIENTE, PermessiAmministrazione::valuta(null, self::MODULO_TUTTO));
        self::assertSame(self::NIENTE, PermessiAmministrazione::valuta(['id' => 0, 'ruolo_id' => 1], self::MODULO_TUTTO));
    }

    public function testIlModuloValeSoloComePerimetroInteroNonLegatoAUnArea(): void
    {
        self::assertSame(self::NIENTE, PermessiAmministrazione::valuta(self::SENZA, [
            ['tipo' => 'modulo_amministrazione', 'pagina_id' => 12],
            ['tipo' => 'modulo_pubblicazioni', 'pagina_id' => 12],
        ]));
    }
}
