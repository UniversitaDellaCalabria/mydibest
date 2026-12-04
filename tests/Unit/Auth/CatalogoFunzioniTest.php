<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\Abilitazioni\CatalogoFunzioni;
use PHPUnit\Framework\TestCase;

/** Il catalogo di ciò che si può assegnare (App\Auth\Abilitazioni\CatalogoFunzioni) è coerente con i moduli del pannello e con i perimetri. */
final class CatalogoFunzioniTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once RADICE_SITO . '/inc/base.php';
        require_once RADICE_SITO . '/inc/sezioni.php';
    }

    public function testOgniModuloDelCatalogoEInModuliPortaleNelloStessoOrdine(): void
    {
        $catalogo = array_keys(CatalogoFunzioni::moduli());
        foreach ($catalogo as $modulo) {
            self::assertArrayHasKey($modulo, MODULI_PORTALE, "«{$modulo}» non è in MODULI_PORTALE");
        }
        self::assertSame(array_values(array_intersect(array_keys(MODULI_PORTALE), $catalogo)), $catalogo);
    }

    public function testOgniPerimetroScrittoInTabellaEsisteEStaNellaColonna(): void
    {
        $tipi = [];
        foreach (CatalogoFunzioni::moduli() as $m) {
            $tipi = array_merge($tipi, [$m['tipo']], $m['anche']);
        }
        foreach (CatalogoFunzioni::funzioni() as $chiave => $f) {
            if ($f['ufficio'] === null) {   // quelle di ufficio non scrivono perimetri
                $tipi[] = $chiave;
            }
        }
        foreach ($tipi as $tipo) {
            self::assertArrayHasKey($tipo, TIPI_AMBITO, "«{$tipo}» non è in TIPI_AMBITO");
            self::assertLessThanOrEqual(40, strlen($tipo), "«{$tipo}» è troppo lungo per abilitazioni_ambito.tipo");
        }
    }

    public function testNessunaChiaveDoppia(): void
    {
        $chiavi = [];
        foreach (CatalogoFunzioni::moduli() as $m) {
            $chiavi = array_merge($chiavi, [$m['tipo']], $m['anche'], array_keys($m['funzioni']));
        }
        self::assertSame(array_values(array_unique($chiavi)), $chiavi);
        self::assertCount(count(CatalogoFunzioni::funzioni()), array_merge(...array_values(array_map(static fn (array $m): array => array_keys($m['funzioni']), CatalogoFunzioni::moduli()))));
    }

    public function testOgniFunzionalitaHaNomeEDescrizione(): void
    {
        foreach (CatalogoFunzioni::funzioni() as $chiave => $f) {
            self::assertNotSame('', $f['nome'], $chiave);
            self::assertNotSame('', $f['descrizione'], $chiave);
        }
        self::assertSame(\App\Assistenza\Costanti::UFFICIO, CatalogoFunzioni::funzioni()['assistenza']['ufficio']);
    }
}
