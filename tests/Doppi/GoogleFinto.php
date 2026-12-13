<?php

declare(strict_types=1);

namespace Tests\Doppi;

use App\Assistenza\Push\ClienteHttp;
use App\Assistenza\Push\GettoneGoogle;

/**
 * Google finto per Firebase: dà i gettoni, riceve i messaggi e risponde quello che la prova ha messo in coda. Le richieste ad altri indirizzi
 * (Web Push) vanno a $altri. Crea anche il file JSON di un account di servizio, con una chiave RSA generata qui.
 */
final class GoogleFinto implements ClienteHttp
{
    /** @var list<array{url: string, intestazioni: list<string>, corpo: string}> */
    public array $richieste = [];

    /** @var list<array{codice: int, corpo: string}> risposte ai messaggi, in ordine; finite queste, 200 */
    public array $risposte = [];

    /** @var array{codice: int, corpo: string}|null risposta alla richiesta del gettone al posto di quella buona */
    public ?array $rispostaGettone = null;

    public string $pubblica = '';
    private int $gettoni = 0;

    public function __construct(private ?ClienteHttp $altri = null)
    {
    }

    /** Scrive il file delle credenziali nella cartella e ritorna il percorso; la chiave pubblica resta in $this->pubblica. */
    public function credenziali(string $cartella): string
    {
        // Windows (XAMPP): senza indicarlo OpenSSL non trova openssl.cnf e non crea la chiave
        $conf = DIRECTORY_SEPARATOR === '\\' && is_file('C:/xampp/php/extras/ssl/openssl.cnf') ? ['config' => 'C:/xampp/php/extras/ssl/openssl.cnf'] : [];
        $k = openssl_pkey_new($conf + ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($k, $privata, null, $conf ?: null);
        $this->pubblica = openssl_pkey_get_details($k)['key'];
        $file = $cartella . '/account-servizio.json';
        file_put_contents($file, json_encode(['type' => 'service_account', 'project_id' => 'mydibest-prova', 'client_email' => 'portale@mydibest-prova.iam.gserviceaccount.com', 'private_key' => $privata]));

        return $file;
    }

    public function post(string $url, array $intestazioni, string $corpo, int $secondi = 5): array
    {
        if (!str_contains($url, 'googleapis.com')) {
            return $this->altri?->post($url, $intestazioni, $corpo, $secondi) ?? ['codice' => 0, 'corpo' => 'indirizzo inatteso'];
        }
        $this->richieste[] = ['url' => $url, 'intestazioni' => $intestazioni, 'corpo' => $corpo];
        if ($url === GettoneGoogle::INDIRIZZO) {
            return $this->rispostaGettone ?? ['codice' => 200, 'corpo' => (string) json_encode(['access_token' => 'gettone-' . ++$this->gettoni, 'expires_in' => 3599, 'token_type' => 'Bearer'])];
        }

        return array_shift($this->risposte) ?? ['codice' => 200, 'corpo' => '{"name":"projects/mydibest-prova/messages/1"}'];
    }

    /** @return int quante volte è stato chiesto un gettone */
    public function gettoniChiesti(): int
    {
        return count(array_filter($this->richieste, static fn (array $r): bool => $r['url'] === GettoneGoogle::INDIRIZZO));
    }

    /** @return list<array<string, mixed>> i «message» partiti, con il gettone usato */
    public function messaggi(): array
    {
        $out = [];
        foreach ($this->richieste as $r) {
            if ($r['url'] !== GettoneGoogle::INDIRIZZO) {
                $out[] = json_decode($r['corpo'], true)['message'] + ['gettone' => str_replace('Authorization: Bearer ', '', $r['intestazioni'][0]), 'indirizzo' => $r['url']];
            }
        }

        return $out;
    }

    /** La risposta di errore di Firebase, nella sua forma. */
    public static function errore(int $codice, string $stato, string $codiceFcm = ''): array
    {
        $e = ['code' => $codice, 'status' => $stato];
        if ($codiceFcm !== '') {
            $e['details'] = [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $codiceFcm]];
        }

        return ['codice' => $codice, 'corpo' => (string) json_encode(['error' => $e])];
    }
}
