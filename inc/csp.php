<?php
// inc/csp.php - Nonce della Content-Security-Policy: uno per richiesta (16 byte casuali, base64).
// config.php lo mette nell'intestazione (script-src 'nonce-...') e ogni script in linea lo ripete nell'attributo nonce,
// scritto con la funzione csp_nonce() al posto del valore.
// Senza dipendenze: si carica da inc/ambiente.php (prima di tutto) e da src/autoload.php (classi e prove).
if (!function_exists('csp_nonce')) {
    function csp_nonce(): string {
        static $nonce = null;
        return $nonce ??= base64_encode(random_bytes(16));
    }
}
if (!function_exists('csp_intestazione')) {
    /**
     * Il testo della Content-Security-Policy di questa richiesta: lo manda config.php per ogni pagina, senza argomenti.
     * $origini: altri server https (solo «https://server», senza percorso) ammessi per script, collegamenti e riquadri.
     * Li usa solo la schermata «Firma qui» di firme.php, per il server di U-Sign.
     *
     * @param list<string> $origini
     */
    function csp_intestazione(array $origini = []): string {
        $altre = '';
        foreach ($origini as $o) {
            if (!is_string($o) || !preg_match('#^https://[a-z0-9.-]+(:\d{1,5})?\z#i', $o)) {
                throw new InvalidArgumentException('Nella Content-Security-Policy si aggiunge solo https://server, senza percorso.');
            }
            $altre .= ' ' . $o;
        }
        // Indirizzo di csp_report.php: dalla radice del portale (le pagine del pannello stanno in /admin)
        $radice = preg_replace('#/admin$#', '', rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/'));
        return "default-src 'self'; script-src 'self' 'nonce-" . csp_nonce() . "'" . $altre . "; "
            . "style-src 'self' 'unsafe-inline'; font-src 'self' data:; img-src 'self' data: blob:; "
            . "connect-src 'self'" . $altre . "; "
            // senza altri server frame-src non c'è e vale default-src
            . ($altre !== '' ? "frame-src 'self'" . $altre . "; " : '')
            . "base-uri 'self'; object-src 'none'; frame-ancestors 'self'; report-uri " . $radice . "/csp_report.php";
    }
}
