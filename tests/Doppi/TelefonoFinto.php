<?php

declare(strict_types=1);

namespace Tests\Doppi;

use App\Assistenza\Push\CurvaEc;

/**
 * L'autenticatore di un telefono, rifatto a mano per le prove: genera una coppia P-256 vera, costruisce clientDataJSON, authenticatorData e
 * attestationObject byte per byte e firma con OpenSSL. Ogni pezzo si può storpiare con le opzioni.
 */
final class TelefonoFinto
{
    public const PRESENTE = 0x01;
    public const VERIFICATA = 0x04;
    public const CON_CREDENZIALE = 0x40;

    public string $credenziale;
    public int $contatore = 0;

    /** @var array{privata: string, pubblica: string} */
    private array $chiavi;

    public function __construct(private string $origine = 'https://dibest2.unical.it', private string $rpId = 'dibest2.unical.it')
    {
        $this->chiavi = self::coppia();
        $this->credenziale = random_bytes(32);
    }

    /**
     * Una coppia P-256 nuova, come CurvaEc::genera(). Su Windows (XAMPP) OpenSSL non trova openssl.cnf da solo: qui glielo si dice, così le prove
     * non devono girare in processi separati.
     *
     * @return array{privata: string, pubblica: string}
     */
    public static function coppia(): array
    {
        $opzioni = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        if (DIRECTORY_SEPARATOR === '\\' && !getenv('OPENSSL_CONF') && is_file('C:/xampp/php/extras/ssl/openssl.cnf')) {
            $opzioni['config'] = 'C:/xampp/php/extras/ssl/openssl.cnf';
        }
        $k = openssl_pkey_new($opzioni);
        $d = $k ? openssl_pkey_get_details($k) : false;
        if (!$d) {
            throw new \RuntimeException('OpenSSL non riesce a creare chiavi P-256: ' . (string) openssl_error_string());
        }

        return [
            'privata' => str_pad($d['ec']['d'], 32, "\0", STR_PAD_LEFT),
            'pubblica' => "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT),
        ];
    }

    public function credenzialeB64(): string
    {
        return CurvaEc::b64uCodifica($this->credenziale);
    }

    public function chiaveB64(): string
    {
        return CurvaEc::b64uCodifica($this->chiavi['pubblica']);
    }

    /**
     * Come la risposta di navigator.credentials.create() mandata dalla pagina (tutto in base64url).
     *
     * @param array<string, mixed> $o tipo, origine, rpId, flag, crossOrigin, cose (mappa COSE), credenziale
     *
     * @return array{clientDataJSON: string, attestationObject: string}
     */
    public function registra(string $sfida, array $o = []): array
    {
        $x = substr($this->chiavi['pubblica'], 1, 32);
        $y = substr($this->chiavi['pubblica'], 33, 32);
        $cose = $o['cose'] ?? [1 => 2, 3 => -7, -1 => 1, -2 => ['bytes' => $x], -3 => ['bytes' => $y]];
        $cred = $o['credenziale'] ?? $this->credenziale;
        $auth = $this->datiAutenticatore($o, self::PRESENTE | self::VERIFICATA | self::CON_CREDENZIALE)
            . str_repeat("\0", 16) . pack('n', strlen($cred)) . $cred . self::cbor($cose);
        $attestazione = self::cbor(['fmt' => 'none', 'attStmt' => ['map' => []], 'authData' => ['bytes' => $auth]]);

        return [
            'clientDataJSON' => CurvaEc::b64uCodifica($this->clientData($o['tipo'] ?? 'webauthn.create', $sfida, $o)),
            'attestationObject' => CurvaEc::b64uCodifica($attestazione),
        ];
    }

    /**
     * Come la risposta di navigator.credentials.get(). Il contatore sale di uno a ogni firma se il telefono ne ha uno (contatore > 0).
     *
     * @param array<string, mixed> $o tipo, origine, rpId, flag, crossOrigin, contatore, privata, rompiFirma
     *
     * @return array{id: string, clientDataJSON: string, authenticatorData: string, signature: string}
     */
    public function firma(string $sfida, array $o = []): array
    {
        if ($this->contatore > 0 && !isset($o['contatore'])) {
            ++$this->contatore;
        }
        $cliente = $this->clientData($o['tipo'] ?? 'webauthn.get', $sfida, $o);
        $auth = $this->datiAutenticatore($o, self::PRESENTE | self::VERIFICATA);
        openssl_sign($auth . hash('sha256', $cliente, true), $firma, CurvaEc::pemPrivata($o['privata'] ?? $this->chiavi['privata'], $this->chiavi['pubblica']), OPENSSL_ALGO_SHA256);
        if (!empty($o['rompiFirma'])) {
            $firma[strlen($firma) - 1] = chr(ord($firma[strlen($firma) - 1]) ^ 1);
        }

        return [
            'id' => $this->credenzialeB64(),
            'clientDataJSON' => CurvaEc::b64uCodifica($cliente),
            'authenticatorData' => CurvaEc::b64uCodifica($auth),
            'signature' => CurvaEc::b64uCodifica($firma),
        ];
    }

    /** @param array<string, mixed> $o */
    private function clientData(string $tipo, string $sfida, array $o): string
    {
        $dati = ['type' => $tipo, 'challenge' => $sfida, 'origin' => $o['origine'] ?? $this->origine, 'crossOrigin' => $o['crossOrigin'] ?? false];

        return (string) json_encode($dati, JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $o */
    private function datiAutenticatore(array $o, int $flag): string
    {
        return hash('sha256', $o['rpId'] ?? $this->rpId, true) . chr($o['flag'] ?? $flag) . pack('N', $o['contatore'] ?? $this->contatore);
    }

    /** Il minimo di CBOR per scrivere le prove: interi, testo, ['bytes' => …], ['map' => […]] e array associativi. */
    public static function cbor(mixed $v): string
    {
        if (is_int($v)) {
            return $v >= 0 ? self::testa(0, $v) : self::testa(1, -1 - $v);
        }
        if (is_string($v)) {
            return self::testa(3, strlen($v)) . $v;
        }
        if (isset($v['bytes']) && count($v) === 1) {
            return self::testa(2, strlen($v['bytes'])) . $v['bytes'];
        }
        if (array_key_exists('map', $v) && count($v) === 1) {
            $v = $v['map'];
        } elseif ($v !== [] && array_is_list($v)) {
            return self::testa(4, count($v)) . implode('', array_map([self::class, 'cbor'], $v));
        }
        $out = self::testa(5, count($v));
        foreach ($v as $chiave => $valore) {
            $out .= self::cbor($chiave) . self::cbor($valore);
        }

        return $out;
    }

    private static function testa(int $tipo, int $n): string
    {
        $t = $tipo << 5;

        return match (true) {
            $n < 24 => chr($t | $n),
            $n < 256 => chr($t | 24) . chr($n),
            $n < 65536 => chr($t | 25) . pack('n', $n),
            default => chr($t | 26) . pack('N', $n),
        };
    }
}
