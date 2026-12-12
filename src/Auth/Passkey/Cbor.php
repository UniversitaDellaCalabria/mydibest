<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

/**
 * Lettore CBOR (RFC 8949) ridotto a quello che serve a WebAuthn: interi, byte, testo, elenchi e mappe, con lunghezza dichiarata.
 * Niente numeri con la virgola, etichette, booleani o lunghezze aperte: ciò che non serve si rifiuta, non si interpreta.
 */
final class Cbor
{
    private const PROFONDITA = 8;

    /**
     * Legge un valore dalla posizione data e la sposta subito dopo (serve alla chiave COSE, che ha dietro altri byte).
     *
     * @throws PasskeyNonValida se i dati sono troncati o di un tipo non ammesso
     */
    public static function leggi(string $dati, int &$pos, int $profondita = 0): mixed
    {
        if ($profondita > self::PROFONDITA) {
            throw new PasskeyNonValida('CBOR annidato troppo.');
        }
        $primo = ord(self::prendi($dati, $pos, 1));
        $tipo = $primo >> 5;
        $n = self::lunghezza($dati, $pos, $primo & 0x1F);

        switch ($tipo) {
            case 0:
                return $n;
            case 1:
                return -1 - $n;
            case 2:
            case 3:
                return self::prendi($dati, $pos, $n);
            case 4:
                $elenco = [];
                for ($i = 0; $i < $n; ++$i) {
                    $elenco[] = self::leggi($dati, $pos, $profondita + 1);
                }

                return $elenco;
            case 5:
                $mappa = [];
                for ($i = 0; $i < $n; ++$i) {
                    $chiave = self::leggi($dati, $pos, $profondita + 1);
                    if (!is_int($chiave) && !is_string($chiave)) {
                        throw new PasskeyNonValida('CBOR: chiave di mappa non ammessa.');
                    }
                    if (array_key_exists($chiave, $mappa)) {
                        throw new PasskeyNonValida('CBOR: chiave di mappa ripetuta.');
                    }
                    $mappa[$chiave] = self::leggi($dati, $pos, $profondita + 1);
                }

                return $mappa;
            default:
                throw new PasskeyNonValida('CBOR: tipo non ammesso (' . $tipo . ').');
        }
    }

    /** Il numero che segue il primo byte: dentro il byte stesso (fino a 23) o nei 1, 2, 4, 8 byte dopo. */
    private static function lunghezza(string $dati, int &$pos, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        if ($info > 27) {
            throw new PasskeyNonValida('CBOR: lunghezza non ammessa.');
        }
        $n = 0;
        foreach (str_split(self::prendi($dati, $pos, 1 << ($info - 24))) as $byte) {
            if ($n > (PHP_INT_MAX >> 8)) {
                throw new PasskeyNonValida('CBOR: numero troppo grande.');
            }
            $n = ($n << 8) | ord($byte);
        }

        return $n;
    }

    private static function prendi(string $dati, int &$pos, int $quanti): string
    {
        if ($quanti < 0 || $quanti > strlen($dati) - $pos) {
            throw new PasskeyNonValida('CBOR: dati troncati.');
        }
        $pezzo = substr($dati, $pos, $quanti);
        $pos += $quanti;

        return $pezzo;
    }
}
