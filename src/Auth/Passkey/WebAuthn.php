<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Assistenza\Push\CurvaEc;

/**
 * I controlli lato server di WebAuthn, senza librerie: registrazione di una passkey (solo chiavi ES256, attestazione «none»: nessuna dichiarazione
 * del produttore viene creduta né controllata) e firma al rientro. Ogni controllo che non passa lancia PasskeyNonValida.
 *
 * origine = «https://host[:porta]» del portale e rpId = l'host: la passkey vale solo per quel sito, e una pagina di un altro sito non ne ottiene di valide.
 * originiApp = le origini dell'app Android («android:apk-key-hash:<impronta del suo certificato>»): quando la WebView chiede la passkey per conto
 * dell'app, il telefono scrive quella al posto dell'indirizzo del portale. Che l'app possa usare il dominio lo controlla Android (assetlinks.json);
 * rpId resta l'host del portale.
 * Si richiedono sempre UP (la persona c'è) e UV (ha sbloccato il telefono: impronta, volto, PIN o sequenza).
 */
final class WebAuthn
{
    private const PRESENTE = 0x01;
    private const VERIFICATA = 0x04;
    private const CON_CREDENZIALE = 0x40;
    private const MASSIMO_ID = 512;

    /** @param list<string> $originiApp */
    public function __construct(private string $origine, private string $rpId, private array $originiApp = [])
    {
    }

    /** Dall'indirizzo del portale («https://host[:porta]/cartella»): l'origine come la scrive il browser (senza la porta di sempre) e l'host. */
    public static function daIndirizzo(string $indirizzo, string $improntaApp = ''): self
    {
        $p = parse_url($indirizzo) ?: [];
        $schema = strtolower((string) ($p['scheme'] ?? 'https'));
        $host = strtolower((string) ($p['host'] ?? ''));
        $porta = (int) ($p['port'] ?? 0);
        $solita = $porta === 0 || ($schema === 'https' && $porta === 443) || ($schema === 'http' && $porta === 80);

        return new self($schema . '://' . $host . ($solita ? '' : ':' . $porta), $host, self::originiDaImpronte($improntaApp));
    }

    /**
     * Dalle impronte SHA-256 del certificato come stanno in assetlinks.json («4D:55:…:3F», più d'una separate da virgola) alle origini dell'app.
     * Quelle scritte male non contano.
     *
     * @return list<string>
     */
    public static function originiDaImpronte(string $impronte): array
    {
        $origini = [];
        foreach (explode(',', $impronte) as $impronta) {
            $esa = str_replace(':', '', trim($impronta));
            if (strlen($esa) === 64 && ctype_xdigit($esa)) {
                $origini[] = 'android:apk-key-hash:' . CurvaEc::b64uCodifica((string) hex2bin($esa));
            }
        }

        return $origini;
    }

    /** L'host del portale (rp.id). */
    public function rpId(): string
    {
        return $this->rpId;
    }

    public function origine(): string
    {
        return $this->origine;
    }

    /**
     * La risposta di navigator.credentials.create().
     *
     * @param string $clientDataJson   i byte di response.clientDataJSON
     * @param string $attestazione     i byte di response.attestationObject
     * @param string $sfida            la sfida data al telefono, in base64url
     *
     * @return array{credenziale: string, chiave: string, contatore: int} identificativo e chiave pubblica (punto di 65 byte) in base64url
     */
    public function registrazione(string $clientDataJson, string $attestazione, string $sfida): array
    {
        $this->controllaClientData($clientDataJson, 'webauthn.create', $sfida);

        $pos = 0;
        $oggetto = Cbor::leggi($attestazione, $pos);
        if (!is_array($oggetto) || !is_string($oggetto['authData'] ?? null)) {
            throw new PasskeyNonValida('Attestazione senza authData.');
        }
        $auth = $oggetto['authData'];
        [$flag, $contatore] = $this->controllaAutenticatore($auth);
        if (($flag & self::CON_CREDENZIALE) === 0) {
            throw new PasskeyNonValida('authData senza la credenziale (flag AT spento).');
        }

        // Dopo i 37 byte fissi: 16 di modello, 2 di lunghezza dell'identificativo, l'identificativo, la chiave COSE
        if (strlen($auth) < 55) {
            throw new PasskeyNonValida('authData troppo corto.');
        }
        $lunghezza = unpack('n', substr($auth, 53, 2))[1];
        if ($lunghezza < 1 || $lunghezza > self::MASSIMO_ID || strlen($auth) < 55 + $lunghezza) {
            throw new PasskeyNonValida('Identificativo della credenziale non valido.');
        }
        $credenziale = substr($auth, 55, $lunghezza);
        $pos = 55 + $lunghezza;
        $punto = $this->puntoDallaChiave(Cbor::leggi($auth, $pos));

        return ['credenziale' => CurvaEc::b64uCodifica($credenziale), 'chiave' => CurvaEc::b64uCodifica($punto), 'contatore' => $contatore];
    }

    /**
     * La risposta di navigator.credentials.get().
     *
     * @param string $clientDataJson i byte di response.clientDataJSON
     * @param string $auth           i byte di response.authenticatorData
     * @param string $firma          i byte di response.signature (DER)
     * @param string $sfida          la sfida data al telefono, in base64url
     * @param string $chiave         la chiave pubblica salvata, in base64url
     *
     * @return int il contatore nuovo
     */
    public function asserzione(string $clientDataJson, string $auth, string $firma, string $sfida, string $chiave, int $contatoreSalvato): int
    {
        $this->controllaClientData($clientDataJson, 'webauthn.get', $sfida);
        [, $contatore] = $this->controllaAutenticatore($auth);

        $punto = CurvaEc::b64uDecodifica($chiave);
        if (strlen($punto) !== 65
            || openssl_verify($auth . hash('sha256', $clientDataJson, true), $firma, CurvaEc::pemPubblica($punto), OPENSSL_ALGO_SHA256) !== 1) {
            throw new PasskeyNonValida('Firma non valida.');
        }
        // Il contatore deve salire. Molti telefoni (le passkey sincronizzate) lo tengono sempre a zero: zero e zero va bene
        if (($contatore !== 0 || $contatoreSalvato !== 0) && $contatore <= $contatoreSalvato) {
            throw new PasskeyNonValida("Contatore non salito (salvato $contatoreSalvato, arrivato $contatore): la passkey potrebbe essere stata copiata.");
        }

        return $contatore;
    }

    private function controllaClientData(string $json, string $tipo, string $sfida): void
    {
        $dati = json_decode($json, true);
        if (!is_array($dati)) {
            throw new PasskeyNonValida('clientDataJSON non leggibile.');
        }
        if (($dati['type'] ?? null) !== $tipo) {
            throw new PasskeyNonValida('Tipo di operazione sbagliato.');
        }
        if ($sfida === '' || !is_string($dati['challenge'] ?? null) || !hash_equals($sfida, $dati['challenge'])) {
            throw new PasskeyNonValida('Sfida diversa da quella data.');
        }
        if (!in_array($dati['origin'] ?? null, [$this->origine, ...$this->originiApp], true)) {
            throw new PasskeyNonValida('Origine sbagliata: ' . mb_substr((string) json_encode($dati['origin'] ?? null), 0, 100));
        }
        if (!empty($dati['crossOrigin'])) {
            throw new PasskeyNonValida('Richiesta partita da un altro sito.');
        }
    }

    /** @return array{0: int, 1: int} flag e contatore di authenticatorData, dopo aver controllato il sito (rpId) e la presenza e verifica della persona */
    private function controllaAutenticatore(string $auth): array
    {
        if (strlen($auth) < 37) {
            throw new PasskeyNonValida('authData troppo corto.');
        }
        if (!hash_equals(hash('sha256', $this->rpId, true), substr($auth, 0, 32))) {
            throw new PasskeyNonValida('authData di un altro sito (rpIdHash).');
        }
        $flag = ord($auth[32]);
        if (($flag & self::PRESENTE) === 0) {
            throw new PasskeyNonValida('La persona non risulta presente (flag UP spento).');
        }
        if (($flag & self::VERIFICATA) === 0) {
            throw new PasskeyNonValida('La persona non ha sbloccato il telefono (flag UV spento).');
        }

        return [$flag, unpack('N', substr($auth, 33, 4))[1]];
    }

    /** La chiave COSE (RFC 9053) → punto di 65 byte. Solo ES256: kty 2 (curva), alg -7, curva 1 (P-256). */
    private function puntoDallaChiave(mixed $cose): string
    {
        if (!is_array($cose) || ($cose[1] ?? null) !== 2 || ($cose[3] ?? null) !== -7 || ($cose[-1] ?? null) !== 1) {
            throw new PasskeyNonValida('Chiave pubblica di un tipo non ammesso (serve ES256).');
        }
        $x = $cose[-2] ?? null;
        $y = $cose[-3] ?? null;
        if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new PasskeyNonValida('Coordinate della chiave pubblica non valide.');
        }
        $punto = "\x04" . $x . $y;
        // OpenSSL rifiuta un punto che non sta sulla curva
        if (openssl_pkey_get_public(CurvaEc::pemPubblica($punto)) === false) {
            throw new PasskeyNonValida('Il punto non sta sulla curva P-256.');
        }

        return $punto;
    }
}
