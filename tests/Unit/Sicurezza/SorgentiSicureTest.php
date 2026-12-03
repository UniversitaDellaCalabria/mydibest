<?php

declare(strict_types=1);

namespace Tests\Unit\Sicurezza;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Legge i sorgenti del portale e si ferma se una falla chiusa dalla revisione del 29/11/2026 ritorna:
 *  a) un caricamento che ammette SVG o HTML (possono contenere JavaScript, e uploads/ è servita senza la CSP del portale);
 *  b) un blocco AJAX del pannello che prende l'area dalla richiesta senza controllare i permessi (email di massa su aree altrui);
 *  c) un CDN pubblico rimesso nella CSP.
 * Sono controlli sul testo: non provano che il codice sia giusto, solo che le tre forme sbagliate non ci sono.
 */
final class SorgentiSicureTest extends TestCase
{
    /** Cartelle della radice che non sono codice del portale in funzione. */
    private const ESCLUSE = ['tests', 'strumenti', 'protocollo', 'documentazione', 'assets', 'vendor', 'cache', 'uploads', 'backups'];

    private const ESTENSIONI_VIETATE = ['svg', 'svgz', 'html', 'htm', 'xhtml', 'image/svg+xml', 'text/html', 'application/xhtml+xml'];

    /** Blocchi AJAX del pannello che leggono l'area senza passare dai permessi: «file» => perché va bene. Oggi nessuno. */
    private const ECCEZIONI_AJAX = [];

    private const CDN = ['cdn.jsdelivr.net', 'cdnjs.cloudflare.com'];

    /** Un'estensione vietata scritta come stringa: un file che non ne ha nessuna non può far scattare la regola a). */
    private const CERCA_CARICAMENTI = '[\'"]\.?(svgz?|x?html?|image/svg\+xml|text/html|application/xhtml\+xml)[\'"]';

    /**
     * I file PHP del portale che contengono l'espressione (senza badare alle maiuscole). Su Google Drive PHP impiega decine di secondi ad aprirli tutti
     * e git pochi: sceglie git, e poi si leggono solo quelli scelti. Anche i file ignorati e quelli non ancora aggiunti. Senza git si guardano tutti.
     *
     * @return list<string> percorsi relativi, in ordine
     */
    private static function file(string $espressione, string $cartella = '.'): array
    {
        $git = ['git', '-c', 'core.quotepath=false', 'grep', '-l', '-I', '-i', '-E', '--untracked', '--no-exclude-standard', '-e', $espressione, '--',
            $cartella === '.' ? '*.php' : $cartella . '/*.php'];
        foreach (self::ESCLUSE as $e) {
            $git[] = ':(exclude)' . $e . '/**';
        }
        $p = proc_open($git, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubi, RADICE_SITO);
        $uscita = $p ? (string) stream_get_contents($tubi[1]) : '';
        $codice = $p ? proc_close($p) : -1;
        if ($codice === 0 || $codice === 1) { // 1 = nessun file
            $file = array_values(array_filter(explode("\n", str_replace("\r", '', $uscita))));
        } else {
            $file = array_values(array_filter(self::tutti($cartella), static fn (string $f): bool => preg_match('~' . $espressione . '~i', self::sorgente($f)) === 1));
        }
        sort($file);

        return $file;
    }

    /** @return list<string> tutti i file PHP del portale nella cartella (solo se git non c'è) */
    private static function tutti(string $cartella): array
    {
        $radice = str_replace('\\', '/', RADICE_SITO);
        $filtro = static function (SplFileInfo $f) use ($radice): bool {
            $rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($radice)), '/');
            if ($f->isDir()) {
                return !str_starts_with($f->getFilename(), '.') && !in_array($rel, self::ESCLUSE, true);
            }

            return $f->getExtension() === 'php';
        };
        $base = $cartella === '.' ? $radice : "$radice/$cartella";
        $out = [];
        foreach (new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), $filtro)) as $f) {
            $out[] = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($radice)), '/');
        }

        return $out;
    }

    /** Il sorgente di un file, letto una volta sola. */
    private static function sorgente(string $file): string
    {
        static $letti = [];

        return $letti[$file] ??= (string) file_get_contents(RADICE_SITO . '/' . $file);
    }

    /** I token senza spazi e commenti: [id (o null per i segni), testo, riga]. @return list<array{0: ?int, 1: string, 2: int}> */
    private static function token(string $codice): array
    {
        $out = [];
        $riga = 1;
        foreach (token_get_all($codice) as $t) {
            [$id, $testo] = is_array($t) ? [$t[0], $t[1]] : [null, $t];
            if (!in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $out[] = [$id, $testo, $riga];
            }
            $riga += substr_count($testo, "\n");
        }

        return $out;
    }

    /**
     * L'indice del segno che chiude quello aperto in $da ( «(», «[» o «{» ).
     *
     * @param list<array{0: ?int, 1: string, 2: int}> $t
     */
    private static function chiusura(array $t, int $da): int
    {
        $livello = 0;
        for ($i = $da, $n = count($t); $i < $n; ++$i) {
            [$id, $testo] = $t[$i];
            if (in_array($testo, ['(', '[', '{'], true) || in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                ++$livello;
            } elseif (in_array($testo, [')', ']', '}'], true) && --$livello === 0) {
                return $i;
            }
        }

        return count($t) - 1;
    }

    /** @param list<array{0: ?int, 1: string, 2: int}> $t */
    private static function testo(array $t, int $da, int $a): string
    {
        return implode(' ', array_column(array_slice($t, $da, $a - $da + 1), 1));
    }

    // ------------------------------------------------------------------ a) caricamenti

    /**
     * Le estensioni (e i tipi) vietate scritte negli argomenti di secure_upload(…) o ->salva(…), oppure in un elenco con il nome di un elenco di
     * estensioni o tipi (ESTENSIONI…, MIME…, TIPI…, $estensioni, $mime…), che poi si passa alle stesse funzioni.
     *
     * @return list<string> «riga N: 'svg'»
     */
    private static function caricamentiPericolosi(string $codice): array
    {
        $t = self::token($codice);
        $trovati = [];
        foreach ($t as $i => [$id, $testo, $riga]) {
            $nome = ltrim($testo, '\\');
            $chiamata = ($nome === 'secure_upload' && ($t[$i - 1][0] ?? null) !== T_FUNCTION)
                || ($testo === 'salva' && in_array($t[$i - 1][0] ?? null, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true));
            $elenco = ($id === T_STRING || $id === T_VARIABLE) && preg_match('/ESTENSIONI|MIME|TIPI|^\$(estensioni|mime|exts?$|allowed)/i', $testo) === 1
                && ($t[$i + 1][1] ?? '') === '=' && ($t[$i + 2][1] ?? '') === '[';
            if ($chiamata && ($t[$i + 1][1] ?? '') === '(') {
                $da = $i + 1;
            } elseif ($elenco) {
                $da = $i + 2;
            } else {
                continue;
            }
            for ($j = $da, $fine = self::chiusura($t, $da); $j <= $fine; ++$j) {
                if ($t[$j][0] === T_CONSTANT_ENCAPSED_STRING && in_array(ltrim(strtolower(substr($t[$j][1], 1, -1)), '.'), self::ESTENSIONI_VIETATE, true)) {
                    $trovati[] = 'riga ' . $t[$j][2] . ': ' . $t[$j][1];
                }
            }
        }

        return $trovati;
    }

    public function testNessunCaricamentoAmmetteSvgOHtml(): void
    {
        $problemi = [];
        foreach (self::file(self::CERCA_CARICAMENTI) as $file) {
            foreach (self::caricamentiPericolosi(self::sorgente($file)) as $p) {
                $problemi[] = "$file, $p";
            }
        }

        self::assertSame([], $problemi, 'SVG e HTML possono contenere JavaScript: non si caricano da nessuna parte');
    }

    public function testIlControlloDeiCaricamentiVedeQuelloCheCerca(): void
    {
        self::assertCount(1, self::caricamentiPericolosi("<?php secure_upload(\$f, \$d, ['png', 'svg'], ['image/png']);"));
        self::assertCount(2, self::caricamentiPericolosi("<?php \$this->upload->salva(\$f, \$d, ['HTML'], ['text/html']);"));
        self::assertCount(1, self::caricamentiPericolosi("<?php class X { private const ESTENSIONI_LOGO = ['jpg', '.svg']; }"));
        self::assertCount(1, self::caricamentiPericolosi("<?php \$mimes_logo = ['image/svg+xml'];"));
        self::assertSame([], self::caricamentiPericolosi("<?php secure_upload(\$f, \$d, ['png'], ['image/png']); // 'svg' no\n\$x = ['html' => 1]; function secure_upload() {}"));
        // ricerche su una cartella sola: quella su tutto il portale costa un paio di secondi e si fa già una volta
        self::assertContains('admin/impostazioni_area.php', self::file('secure_upload|->salva', 'admin'), 'il controllo legge davvero i file del portale');
        self::assertContains('inc/sistema.php', self::file('secure_upload', 'inc'));
        foreach (["'svg'", '".SVGZ"', "'xhtml'", "'text/html'", "'image/svg+xml'"] as $vietata) {
            self::assertSame(1, preg_match('~' . self::CERCA_CARICAMENTI . '~i', $vietata), "la scelta dei file deve trovare $vietata");
        }
    }

    // ------------------------------------------------------------------ b) blocchi AJAX del pannello

    /**
     * I blocchi AJAX di un file del pannello: il corpo degli «if» la cui condizione nomina un parametro ajax…; se il nome del file contiene
     * «ajax» o comincia per «api_», tutto il file.
     *
     * @param list<array{0: ?int, 1: string, 2: int}> $t
     * @return list<array{0: int, 1: int}> primo e ultimo token
     */
    private static function blocchiAjax(string $file, array $t): array
    {
        if (preg_match('/ajax|^api_/i', basename($file)) === 1) {
            return [[0, count($t) - 1]];
        }
        $blocchi = [];
        foreach ($t as $i => [$id]) {
            if (!in_array($id, [T_IF, T_ELSEIF], true)) {
                continue;
            }
            $fineCond = self::chiusura($t, $i + 1);
            if (preg_match('/[\'"]ajax/i', self::testo($t, $i + 1, $fineCond)) === 1 && ($t[$fineCond + 1][1] ?? '') === '{') {
                $blocchi[] = [$fineCond + 1, self::chiusura($t, $fineCond + 1)];
            }
        }

        return $blocchi;
    }

    /**
     * @return list<string> «riga N»: blocchi AJAX che leggono p_id dalla richiesta e non nominano ContestoPannello o Permessi, né nel blocco né
     *                      nelle funzioni dello stesso file che il blocco chiama
     */
    private static function ajaxSenzaPermessi(string $file, string $codice): array
    {
        $t = self::token($codice);
        $funzioni = [];
        foreach ($t as $i => [$id]) {
            if ($id === T_FUNCTION && ($t[$i + 1][0] ?? null) === T_STRING) {
                for ($j = $i + 2; isset($t[$j]) && $t[$j][1] !== '{'; ++$j);
                if (isset($t[$j])) {
                    $funzioni[$t[$i + 1][1]] = self::testo($t, $j, self::chiusura($t, $j));
                }
            }
        }
        $problemi = [];
        foreach (self::blocchiAjax($file, $t) as [$da, $a]) {
            $blocco = self::testo($t, $da, $a);
            if (preg_match('/\$_(POST|GET|REQUEST) \[ [\'"]p_id[\'"] \]/', $blocco) !== 1) {
                continue;
            }
            foreach ($funzioni as $nome => $corpo) {
                if (preg_match('/\b' . preg_quote($nome, '/') . ' \(/', $blocco) === 1) {
                    $blocco .= ' ' . $corpo;
                }
            }
            if (preg_match('/ContestoPannello|Permessi\b|-> permessi \(/', $blocco) !== 1) {
                $problemi[] = 'riga ' . $t[$da][2];
            }
        }

        return $problemi;
    }

    public function testIBlocchiAjaxDelPannelloControllanoIPermessiDellArea(): void
    {
        $problemi = [];
        $conAjax = self::file('ajax', 'admin');
        foreach (self::file('p_id', 'admin') as $file) {
            // senza «ajax» nel testo né nel nome non ci sono blocchi AJAX da guardare
            if (isset(self::ECCEZIONI_AJAX[$file]) || (!in_array($file, $conAjax, true) && preg_match('/ajax|^api_/i', basename($file)) !== 1)) {
                continue;
            }
            foreach (self::ajaxSenzaPermessi($file, self::sorgente($file)) as $p) {
                $problemi[] = "$file, $p";
            }
        }

        self::assertSame([], $problemi, 'un blocco AJAX che prende p_id dalla richiesta deve chiedere i permessi a ContestoPannello o a Permessi');
    }

    public function testIlControlloDegliAjaxVedeQuelloCheCerca(): void
    {
        $cattivo = "<?php if (isset(\$_POST['ajax_action'])) { \$p = (int)\$_POST['p_id']; if (in_array(\$_SESSION['utente_ruolo_id'], [1, 2])) { invia(\$p); } }";
        self::assertCount(1, self::ajaxSenzaPermessi('admin/x.php', $cattivo));
        self::assertCount(1, self::ajaxSenzaPermessi('admin/x_ajax.php', "<?php echo elenco((int)\$_GET['p_id']);"), 'un file di sole risposte AJAX conta per intero');
        $buono = "<?php function puo(int \$p): bool { return App::get(ContestoPannello::class)->area(\$r) === \$p; }\n"
            . "if (isset(\$_GET['ajax_x'])) { if (!puo((int)\$_GET['p_id'])) exit; }";
        self::assertSame([], self::ajaxSenzaPermessi('admin/x.php', $buono), 'il controllo può stare in una funzione dello stesso file');
        self::assertSame([], self::ajaxSenzaPermessi('admin/x.php', "<?php if (isset(\$_POST['salva'])) { \$p = \$_POST['p_id']; }"), 'non è un blocco AJAX');
        self::assertGreaterThanOrEqual(2, count(self::blocchiAjax('admin/iscritti.php', self::token(self::sorgente('admin/iscritti.php')))), 'nel codice vero i blocchi AJAX si trovano');
        foreach (array_keys(self::ECCEZIONI_AJAX) as $file) {
            self::assertFileExists(RADICE_SITO . '/' . $file,'un\'eccezione per un file che non c\'è più si toglie');
        }
    }

    // ------------------------------------------------------------------ c) CSP

    public function testNessunCdnNellaCsp(): void
    {
        $codice = self::testo($t = self::token(self::sorgente('config.php')), 0, count($t) - 1); // senza commenti
        self::assertStringContainsString('Content-Security-Policy', $codice);
        $codice .= self::testo($t = self::token(self::sorgente('inc/csp.php')), 0, count($t) - 1); // il testo dell'intestazione
        foreach (self::CDN as $cdn) {
            self::assertStringNotContainsString($cdn, $codice, "da $cdn si può caricare qualunque pacchetto: chi inserisse HTML aggirerebbe la CSP");
        }
    }
}
