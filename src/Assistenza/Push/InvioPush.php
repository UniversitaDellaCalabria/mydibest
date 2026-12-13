<?php

declare(strict_types=1);

namespace App\Assistenza\Push;

use App\Core\Ambiente;
use Throwable;

/**
 * Manda una notifica push a una sottoscrizione (il «recapito» di un browser): cifra il messaggio, firma la richiesta con le chiavi VAPID e la spedisce
 * al servizio push indicato dalla sottoscrizione. Una risposta 404 o 410 vuol dire che la persona ha tolto il permesso o il browser non c'è più:
 * la sottoscrizione va eliminata. I recapiti «fcm:<token>» (l'app Android) vanno invece a Firebase (InvioFcm), senza chiavi di cifratura.
 */
final class InvioPush
{
    /** Quanti secondi si aspetta al massimo il servizio push: chi sta facendo un'azione sul portale non deve restare fermo. */
    public const ATTESA = 5;

    public function __construct(private ChiaviVapid $chiavi, private ClienteHttp $http, private ?Ambiente $ambiente = null, private ?InvioFcm $fcm = null)
    {
    }

    public function attivo(): bool
    {
        return $this->chiavi->disponibili();
    }

    /** Le notifiche al telefono (Firebase) sono configurate? */
    public function fcmAttivo(): bool
    {
        return $this->fcm !== null && $this->fcm->attivo();
    }

    /**
     * @param array{endpoint: string, p256dh: string, auth: string} $sottoscrizione
     * @param string $urgenza very-low, low, normal o high (le chat in attesa sono «high»)
     * @param string $categoria una di CategorieAvvisi: serve solo a Firebase (il canale dell'app)
     * @return array{ok: bool, scaduta: bool, codice: int, errore: string, nostro?: bool} «nostro»: guasto del portale, non del recapito
     */
    public function invia(array $sottoscrizione, string $messaggio, int $ttl = 3600, string $urgenza = 'normal', string $categoria = ''): array
    {
        // Copia di prova (AMBIENTE=prova): le notifiche non partono mai, si scrive solo nel registro degli errori del server
        if (($this->ambiente ?? Ambiente::corrente())->inProva()) {
            $titolo = json_decode($messaggio, true)['titolo'] ?? ''; // solo il titolo: il testo può contenere dati personali
            error_log('[Push][prova] notifica non inviata (ambiente di prova): «' . substr((string) (is_string($titolo) ? $titolo : ''), 0, 80) . '»');

            return ['ok' => false, 'scaduta' => false, 'codice' => 0, 'errore' => 'Ambiente di prova: le notifiche non vengono inviate'];
        }
        if (str_starts_with($sottoscrizione['endpoint'], InvioFcm::PREFISSO)) {
            return $this->fcm !== null
                ? $this->fcm->invia($sottoscrizione['endpoint'], $messaggio, $ttl, $urgenza, $categoria)
                : ['ok' => false, 'scaduta' => false, 'codice' => 0, 'errore' => 'Firebase non configurato', 'nostro' => true];
        }
        if (!$this->chiavi->disponibili()) {
            return ['ok' => false, 'scaduta' => false, 'codice' => 0, 'errore' => 'Chiavi VAPID mancanti nel .env'];
        }
        try {
            $corpo = CifraturaPush::cifra($messaggio, CurvaEc::b64uDecodifica($sottoscrizione['p256dh']), CurvaEc::b64uDecodifica($sottoscrizione['auth']));
            $r = $this->http->post($sottoscrizione['endpoint'], [
                'Authorization: ' . $this->chiavi->autorizzazione($sottoscrizione['endpoint']),
                'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream', 'Content-Length: ' . strlen($corpo),
                'TTL: ' . max(0, $ttl), 'Urgency: ' . (in_array($urgenza, ['very-low', 'low', 'normal', 'high'], true) ? $urgenza : 'normal'),
            ], $corpo, self::ATTESA);
        } catch (Throwable $e) {
            return ['ok' => false, 'scaduta' => false, 'codice' => 0, 'errore' => $e->getMessage()];
        }

        return [
            'ok' => $r['codice'] >= 200 && $r['codice'] < 300, 'scaduta' => in_array($r['codice'], [404, 410], true), 'codice' => $r['codice'],
            'errore' => $r['codice'] >= 200 && $r['codice'] < 300 ? '' : $r['corpo'],
        ];
    }
}
