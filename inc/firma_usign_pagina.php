<?php
// inc/firma_usign_pagina.php - La firma remota sulle pagine del link email (firma_incarico.php, firma_verbale.php, firma_pratica.php).
// Lo stato viene da App\Firme\AzioniFirmaRemota::perPagina(). I moduli vanno tutti a firme.php (la schermata «Firma qui» e la sua
// Content-Security-Policy stanno solo lì) con il campo «torna»: alla fine si torna alla pagina di partenza.
require_once __DIR__ . '/firma_qui_vista.php';

if (!function_exists('firma_usign_pagina')) {
    /**
     * @param array{chiave: string, sito: bool, qui: bool, inFirma: bool, quiAperta: int, quiPuo: bool} $stato
     * @param string $cosa «questa lettera», «questa dichiarazione», «questo verbale», «questa pratica»
     * @param string $torna l'indirizzo della pagina di partenza
     * @return string '' = niente da mostrare
     */
    function firma_usign_pagina(array $stato, string $cosa, string $torna): string {
        if ($stato['chiave'] === '' || (!$stato['sito'] && !$stato['inFirma'])) {
            return '';
        }
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $scrivania = 'firme.php?tipo=' . explode(':', $stato['chiave'])[0];
        $card = static fn (string $titolo, string $corpo): string => '<div class="card border-0 shadow-sm mb-3"><div class="card-body">'
            . '<h2 class="h6 fw-bold"><i class="fa fa-file-signature me-1 text-danger" aria-hidden="true"></i>' . $h($titolo) . '</h2>' . $corpo . '</div></div>';
        $modulo = '<form method="post" action="' . $h($scrivania) . '">' . (new \App\Auth\Csrf(new \App\Auth\SessioneNativa()))->campo()
            . '<input type="hidden" name="torna" value="' . $h($torna) . '">';

        if ($stato['quiAperta'] > 0) {
            $campi = [['processo', $stato['quiAperta']], ['torna', $torna]];

            // «Firma qui» spenta a firma iniziata: non si può continuare, si può solo annullare
            $testo = $stato['quiPuo'] ? 'Hai iniziato a firmare ' . $cosa . ' qui nel portale e non hai finito.'
                : 'La firma qui non è disponibile in questo momento: annulla la richiesta e firma in un altro modo.';

            return $card('Hai una firma in corso', '<p class="small mb-2">' . $h($testo) . '</p>'
                . '<div class="d-flex flex-wrap gap-2">'
                . ($stato['quiPuo'] ? firma_qui_modulo($scrivania, [['azione', 'usign_qui_riprendi'], ...$campi], 'Continua la firma', 'btn-danger fw-bold') : '')
                . firma_qui_modulo($scrivania, [['azione', 'usign_annulla'], ...$campi], 'Annulla', 'btn-outline-secondary',
                    'data-conferma="Annullare la firma? I documenti restano da firmare." data-conferma-pulsante="Sì, annulla"')
                . '</div>');
        }
        if ($stato['inFirma']) {
            return $card('In firma su U-Sign', '<p class="small mb-2">Hai già chiesto di firmare ' . $h($cosa) . ' con U-Sign. Firma su U-Sign (PIN e OTP), poi torna qui: la firma si registra da sola. Dalla scrivania delle firme puoi riaprire U-Sign o annullare la richiesta.</p>'
                . '<a class="btn btn-sm btn-outline-danger fw-bold" href="' . $h($scrivania) . '"><i class="fa fa-pen-nib me-1" aria-hidden="true"></i>Apri la scrivania delle firme</a>');
        }
        if ($stato['qui']) {
            return $modulo . $card('Firma qui', '<p>Firmi in questa pagina con il PIN della firma e il codice dell\'app Aruba, senza andare su altri siti.</p>'
                . '<button type="submit" name="usign_qui_riga" value="' . $h($stato['chiave']) . '" class="btn btn-lg btn-danger fw-bold"><i class="fa fa-pen-nib me-1" aria-hidden="true"></i>Firma qui</button>'
                . '<div class="mt-2"><button type="submit" name="usign_riga" value="' . $h($stato['chiave']) . '" class="btn btn-sm btn-outline-secondary">oppure firma sul sito di U-Sign</button></div>')
                . '</form>';
        }

        return $modulo . '<input type="hidden" name="usign_riga" value="' . $h($stato['chiave']) . '">'
            . $card('Firma con U-Sign', '<p class="small text-secondary">La firma remota di Ateneo: entri su U-Sign con UNICAL_ID e firmi con PIN e OTP. Il portale non vede le tue credenziali e registra la firma quando torni.</p>'
                . '<button type="submit" class="btn btn-danger fw-bold"><i class="fa fa-pen-nib me-1" aria-hidden="true"></i>Firma con U-Sign</button>')
            . '</form>';
    }
}
