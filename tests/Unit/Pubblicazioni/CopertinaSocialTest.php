<?php

declare(strict_types=1);

namespace Tests\Unit\Pubblicazioni;

use App\Pubblicazioni\CopertinaSocial;
use PHPUnit\Framework\TestCase;

/** v160: dove va l'immagine sulla tela 1080×1350 della copertina per i social (conti soli, senza GD). */
final class CopertinaSocialTest extends TestCase
{
    public function testLocandinaOrizzontaleTuttaLaLarghezzaEBiancoSopraESotto(): void
    {
        $this->assertSame(['x' => 0, 'y' => 371, 'l' => 1080, 'a' => 608], CopertinaSocial::misure(1920, 1080));
    }

    public function testLocandinaVerticaleTuttaLAltezzaEBiancoAiLati(): void
    {
        // un A4 in piedi (2480×3508): più stretto di 4:5
        $this->assertSame(['x' => 63, 'y' => 0, 'l' => 954, 'a' => 1350], CopertinaSocial::misure(2480, 3508));
        $this->assertSame(['x' => 160, 'y' => 0, 'l' => 759, 'a' => 1350], CopertinaSocial::misure(1080, 1920));
    }

    public function testGiaQuattroACinqueRiempieTutto(): void
    {
        $tutta = ['x' => 0, 'y' => 0, 'l' => 1080, 'a' => 1350];
        $this->assertSame($tutta, CopertinaSocial::misure(1080, 1350));
        $this->assertSame($tutta, CopertinaSocial::misure(2160, 2700));
        $this->assertSame($tutta, CopertinaSocial::misure(400, 500));
    }

    public function testImmaginePiccolaSiIngrandisce(): void
    {
        $this->assertSame(['x' => 0, 'y' => 135, 'l' => 1080, 'a' => 1080], CopertinaSocial::misure(100, 100));
        $this->assertSame(['x' => 0, 'y' => 405, 'l' => 1080, 'a' => 540], CopertinaSocial::misure(2, 1));
    }

    public function testStrisceEMisureAssurdeRestanoDentroLaTela(): void
    {
        $this->assertSame(['x' => 0, 'y' => 674, 'l' => 1080, 'a' => 1], CopertinaSocial::misure(100000, 10));
        $this->assertSame(['x' => 539, 'y' => 0, 'l' => 1, 'a' => 1350], CopertinaSocial::misure(1, 100000));
        $this->assertSame(['x' => 0, 'y' => 135, 'l' => 1080, 'a' => 1080], CopertinaSocial::misure(0, -5));
    }
}
