<?php

declare(strict_types=1);

namespace Tests\Doppi;

use App\Assistenza\Push\ClienteHttp;
use App\Assistenza\Push\CurvaEc;

/**
 * Il servizio push (Google, Mozilla…) finto: crea i browser con le loro chiavi, tiene le richieste ricevute e le decifra come farebbe il browser,
 * così nelle prove si vede anche quello che sta dentro il messaggio (titolo, corpo, url, tag).
 */
final class ServizioPushFinto implements ClienteHttp
{
    public int $risposta = 201;

    /** @var list<array{url: string, intestazioni: list<string>, corpo: string}> */
    private array $richieste = [];

    /** @var list<int> quanti secondi si è disposti ad aspettare, richiesta per richiesta */
    public array $attese = [];

    /** @var array<string, array{privata: string, pubblica: string, auth: string}> indirizzo => chiavi di quel browser */
    private array $browser = [];

    public function post(string $url, array $intestazioni, string $corpo, int $secondi = 10): array
    {
        $this->attese[] = $secondi;
        $this->richieste[] = ['url' => $url, 'intestazioni' => $intestazioni, 'corpo' => $corpo];

        return ['codice' => $this->risposta, 'corpo' => ''];
    }

    /** @return array{endpoint: string, keys: array{p256dh: string, auth: string}} un browser nuovo, nella forma che manda la pagina */
    public function dispositivo(string $nome): array
    {
        $endpoint = "https://push.example.org/wpush/$nome-12345678";
        $k = CurvaEc::genera();
        $auth = random_bytes(16);
        $this->browser[$endpoint] = ['privata' => $k['privata'], 'pubblica' => $k['pubblica'], 'auth' => $auth];

        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => CurvaEc::b64uCodifica($k['pubblica']), 'auth' => CurvaEc::b64uCodifica($auth)]];
    }

    /** @return list<array{endpoint: string, urgenza: string, ttl: int, titolo: string, corpo: string, url: string, tag: string}> le notifiche partite, in ordine */
    public function notifiche(): array
    {
        $out = [];
        foreach ($this->richieste as $r) {
            $h = [];
            foreach ($r['intestazioni'] as $riga) {
                [$n, $v] = explode(': ', $riga, 2);
                $h[$n] = $v;
            }
            $messaggio = (array) json_decode($this->decifra($r['url'], $r['corpo']), true);
            $out[] = ['endpoint' => $r['url'], 'urgenza' => $h['Urgency'], 'ttl' => (int) $h['TTL']] + $messaggio;
        }

        return $out;
    }

    /** Il contrario di CifraturaPush::cifra (RFC 8291, un solo blocco): intestazione con sale e chiave di chi manda, poi il messaggio. */
    private function decifra(string $endpoint, string $corpo): string
    {
        $b = $this->browser[$endpoint];
        $sale = substr($corpo, 0, 16);
        $mittente = substr($corpo, 21, 65);
        $segreto = CurvaEc::accordo($b['privata'], $b['pubblica'], $mittente);
        $ikm = hash_hkdf('sha256', $segreto, 32, "WebPush: info\0" . $b['pubblica'] . $mittente, $b['auth']);
        $chiave = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sale);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sale);
        $chiaro = openssl_decrypt(substr($corpo, 86, -16), 'aes-128-gcm', $chiave, OPENSSL_RAW_DATA, $nonce, substr($corpo, -16));
        if ($chiaro === false) {
            throw new \RuntimeException('Il messaggio non si decifra con le chiavi di ' . $endpoint);
        }

        return substr($chiaro, 0, -1); // l'ultimo byte (0x02) segna la fine dei dati
    }
}
