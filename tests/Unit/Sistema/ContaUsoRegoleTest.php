<?php

declare(strict_types=1);

namespace Tests\Unit\Sistema;

use App\Auth\Pubblico;
use App\Sistema\ContaUso;
use PHPUnit\Framework\TestCase;

/** Le regole delle statistiche d'uso (App\Sistema\ContaUso) che non vogliono il database: dispositivo, profilo, chiavi delle pagine, stesso sito. */
final class ContaUsoRegoleTest extends TestCase
{
    public function testDispositivo(): void
    {
        self::assertSame('app', ContaUso::dispositivo('Mozilla/5.0 (Linux; Android 14) Mobile MyDiBESTApp/2.1 (Android)'));
        self::assertSame('telefono', ContaUso::dispositivo('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148'));
        self::assertSame('telefono', ContaUso::dispositivo('Mozilla/5.0 (Linux; Android 14) Chrome/120 Mobile Safari/537.36'));
        self::assertSame('computer', ContaUso::dispositivo('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120 Safari/537.36'));
        self::assertSame('computer', ContaUso::dispositivo('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) Mobile/15E148'), 'i tablet contano come computer');
        self::assertSame('computer', ContaUso::dispositivo(null));
    }

    public function testProfilo(): void
    {
        $p = static fn (string ...$profili): string => ContaUso::profilo(false, true, array_values($profili));

        self::assertSame('gestione', ContaUso::profilo(true, true, [Pubblico::STUDENTI]));
        self::assertSame('ospite', ContaUso::profilo(false, false, []));
        self::assertSame('studente', $p(Pubblico::REGISTRATI, Pubblico::STUDENTI));
        self::assertSame('personale', $p(Pubblico::REGISTRATI, Pubblico::STUDENTI, Pubblico::DOCENTI), 'personale vince su studente');
        self::assertSame('personale', $p(Pubblico::PTA, Pubblico::SCUOLE));
        self::assertSame('scuola', $p(Pubblico::SCUOLE, Pubblico::ESTERNI));
        self::assertSame('azienda', $p(Pubblico::AZIENDE, Pubblico::ESTERNI));
        self::assertSame('esterno', $p(Pubblico::SCUOLE, Pubblico::AZIENDE));
        self::assertSame('esterno', $p(Pubblico::ESTERNI), 'non si sa se scuola o azienda');
        self::assertSame('altro', $p(Pubblico::REGISTRATI), 'entrato ma in nessun gruppo');
    }

    public function testPagineAmmesse(): void
    {
        foreach (['index', 'agenda', 'area_personale', 'admin/sistema'] as $chiave) {
            self::assertTrue(ContaUso::paginaEsiste(RADICE_SITO, $chiave), $chiave);
        }
        // inventate, fuori dalle tre cartelle o scritte per risalire il disco
        foreach (['', 'non_esiste', '../config', 'admin/../config', 'pagine/agenda', 'src/bootstrap', 'inc/base', 'sistema', 'admin/agenda', 'agenda.php', "agenda\n", 'Agenda', 'area:1'] as $chiave) {
            self::assertFalse(ContaUso::paginaEsiste(RADICE_SITO, $chiave), $chiave);
        }
    }

    public function testChiaveDellaPaginaAperta(): void
    {
        self::assertSame('index', ContaUso::chiavePagina('/mydibest/index.php'));
        self::assertSame('agenda', ContaUso::chiavePagina('/agenda.php'));
        self::assertSame('admin/index', ContaUso::chiavePagina('/mydibest/admin/index.php'));
        self::assertSame('area:4', ContaUso::chiavePagina('/mydibest/area.php', 4));
        self::assertSame('', ContaUso::chiavePagina('/mydibest/area.php'), 'un\'area che non c\'è non si conta');
    }

    public function testStessoSito(): void
    {
        self::assertTrue(ContaUso::stessoSito('same-origin', null, null));
        foreach (['same-site', 'cross-site', 'none', ''] as $sfs) {
            self::assertFalse(ContaUso::stessoSito($sfs, 'https://a.it', 'a.it'), "Sec-Fetch-Site «{$sfs}» comanda su Origin");
        }
        self::assertTrue(ContaUso::stessoSito(null, 'https://a.it', 'a.it'));
        self::assertTrue(ContaUso::stessoSito(null, 'http://127.0.0.1:8080', '127.0.0.1:8080'));
        self::assertFalse(ContaUso::stessoSito(null, 'https://altro.it', 'a.it'));
        self::assertFalse(ContaUso::stessoSito(null, 'null', 'a.it'));
        self::assertFalse(ContaUso::stessoSito(null, null, 'a.it'), 'senza nessuna delle due non si conta');
    }
}
