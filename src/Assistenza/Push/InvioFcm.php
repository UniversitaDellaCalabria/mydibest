<?php

declare(strict_types=1);

namespace App\Assistenza\Push;

use Throwable;

/**
 * Manda una notifica al telefono con Firebase (FCM HTTP v1). Il recapito è «fcm:<token del telefono>». Il messaggio è di soli dati (titolo, testo, link,
 * tag, categoria): la notifica la costruisce l'app, con i suoi canali. Si passa da InvioPush, che ferma tutto nella copia di prova.
 */
final class InvioFcm
{
    public const PREFISSO = 'fcm:';

    public function __construct(private CredenzialiFcm $credenziali, private GettoneGoogle $gettone, private ClienteHttp $http)
    {
    }

    public function attivo(): bool
    {
        return $this->credenziali->disponibili();
    }

    /** «fcm:<token>»: solo i caratteri dei token di Firebase e una lunghezza sensata. */
    public static function recapitoValido(string $endpoint): bool
    {
        return preg_match('/^fcm:[A-Za-z0-9_:\-]{32,900}\z/', $endpoint) === 1;
    }

    /**
     * «nostro» = il guasto è del portale (credenziali, gettone), non del telefono: il recapito non va contato tra quelli che non rispondono.
     *
     * @return array{ok: bool, scaduta: bool, codice: int, errore: string, nostro?: bool}
     */
    public function invia(string $endpoint, string $messaggio, int $ttl, string $urgenza, string $categoria): array
    {
        $c = $this->credenziali->leggi();
        if ($c === null) {
            return ['ok' => false, 'scaduta' => false, 'codice' => 0, 'errore' => 'Firebase non configurato', 'nostro' => true];
        }
        $m = (array) json_decode($messaggio, true);
        $dati = [
            'titolo' => (string) ($m['titolo'] ?? ''), 'testo' => (string) ($m['corpo'] ?? ''), 'link' => (string) ($m['url'] ?? ''),
            'tag' => (string) ($m['tag'] ?? ''), 'categoria' => $categoria,
        ];
        if (!empty($m['avviso'])) { // il numero nell'elenco «Notifiche» dell'app
            $dati['avviso'] = (string) $m['avviso'];
        }
        $corpo = (string) json_encode(['message' => [
            'token' => substr($endpoint, strlen(self::PREFISSO)),
            'data' => $dati,
            'android' => ['priority' => $urgenza === 'high' || in_array($categoria, ['sos', 'assistenza'], true) ? 'HIGH' : 'NORMAL', 'ttl' => max(0, $ttl) . 's'],
        ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        // un 401 vuol dire gettone tenuto da parte non più buono: se ne chiede uno nuovo e si riprova una volta
        for ($giro = 1; ; ++$giro) {
            $gettone = $this->gettone->gettone();
            if ($gettone === null) {
                return ['ok' => false, 'scaduta' => false, 'codice' => 0, 'errore' => 'Gettone di Google non ottenuto', 'nostro' => true];
            }
            try {
                $r = $this->http->post(
                    'https://fcm.googleapis.com/v1/projects/' . $c['progetto'] . '/messages:send',
                    ['Authorization: Bearer ' . $gettone, 'Content-Type: application/json'],
                    $corpo,
                    InvioPush::ATTESA
                );
            } catch (Throwable $e) {
                return ['ok' => false, 'scaduta' => false, 'codice' => 0, 'errore' => $e->getMessage()];
            }
            if ($r['codice'] !== 401) {
                break;
            }
            $this->gettone->dimentica();
            if ($giro === 2) {
                break;
            }
        }
        if ($r['codice'] >= 200 && $r['codice'] < 300) {
            return ['ok' => true, 'scaduta' => false, 'codice' => $r['codice'], 'errore' => ''];
        }
        $errore = (array) (((array) json_decode($r['corpo'], true))['error'] ?? []);
        $codici = array_column((array) ($errore['details'] ?? []), 'errorCode');
        // l'app è stata tolta o il token non esiste più (come i 404/410 di Web Push)
        $scaduta = ($errore['status'] ?? '') === 'NOT_FOUND' || in_array('UNREGISTERED', $codici, true);

        return [
            'ok' => false, 'scaduta' => $scaduta, 'codice' => $r['codice'], 'errore' => $r['corpo'],
            'nostro' => !$scaduta && ($r['codice'] === 401 || ($r['codice'] === 403 && !in_array('SENDER_ID_MISMATCH', $codici, true))),
        ];
    }
}
