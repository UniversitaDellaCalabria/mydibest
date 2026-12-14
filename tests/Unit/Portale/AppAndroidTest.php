<?php

declare(strict_types=1);

namespace Tests\Unit\Portale;

use App\Portale\AppAndroid;
use PHPUnit\Framework\TestCase;

/** Testata e menu nascosti solo nell'app Android: fuori dall'app header.php non aggiunge un solo byte. */
final class AppAndroidTest extends TestCase
{
    private const APP = 'Mozilla/5.0 (Linux; Android 16; SM-F966B; wv) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36 MyDiBESTApp/2.0 (Android)';
    private const CHROME = 'Mozilla/5.0 (Linux; Android 16; SM-F966B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36';

    public function testFuoriDallAppNonSiAggiungeNiente(): void
    {
        foreach ([null, '', self::CHROME, 'MyDiBESTApp senza versione'] as $ua) {
            self::assertFalse(AppAndroid::eLaApp($ua));
            self::assertSame('', AppAndroid::classeHtml($ua));
            self::assertSame('', AppAndroid::stile($ua, RADICE_SITO));
        }
    }

    public function testNellAppLaClasseEIlFoglioDiStile(): void
    {
        self::assertSame(' class="app-android"', AppAndroid::classeHtml(self::APP));
        self::assertMatchesRegularExpression('#^<link rel="stylesheet" href="assets/css/app-android\.css\?v=\d+">\n$#', AppAndroid::stile(self::APP, RADICE_SITO));
        self::assertStringContainsString('html.app-android .it-header-wrapper', (string) file_get_contents(RADICE_SITO . '/assets/css/app-android.css'));
    }

    /** header.php chiama i due metodi nei due punti giusti, e il CSS nasconde classi che la testata usa davvero. */
    public function testLaTestataLiUsaEDiSoloQuesto(): void
    {
        $testata = (string) file_get_contents(RADICE_SITO . '/header.php');

        self::assertStringContainsString('<html lang="it"<?php echo \App\Portale\AppAndroid::classeHtml(', $testata);
        self::assertStringContainsString("AppAndroid::stile(\$_SERVER['HTTP_USER_AGENT'] ?? '', __DIR__); ?></head>", $testata);
        foreach (['top-bar-istituzionale', 'it-header-wrapper', 'ui-z-999'] as $classe) {
            self::assertMatchesRegularExpression('/class="[^"]*\b' . $classe . '\b/', $testata, "header.php non usa più la classe {$classe}");
        }
    }
}
