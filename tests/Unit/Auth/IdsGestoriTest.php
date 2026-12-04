<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\Abilitazioni\IdsGestori;
use PHPUnit\Framework\TestCase;

final class IdsGestoriTest extends TestCase
{
    public function testIdsGestoriUniscePiuFormati(): void
    {
        self::assertSame([4, 7, 9, 12], IdsGestori::daCampi(4, '7, 9,x', '{"9":["full"],"12":["eventi"]}'));
        self::assertSame([], IdsGestori::daCampi(0, '', ''));
    }
}
