<?php

declare(strict_types=1);

namespace Unical\USign;

/** Trasporto vero con l'estensione curl: certificato del server sempre verificato, nessun redirect seguito. */
final class TrasportoCurl implements Trasporto
{
    public function __construct(private readonly int $timeout = 30)
    {
    }

    public function richiesta(
        string $metodo,
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $intestazioni = [],
        string|array|null $corpo = null,
    ): RispostaHttp {
        $risposte = [];
        $opzioni = $this->opzioni($metodo, $url, $intestazioni, $corpo);
        $opzioni[CURLOPT_HEADERFUNCTION] = static function ($curl, string $riga) use (&$risposte): int {
            $parti = explode(':', $riga, 2);
            if (count($parti) === 2) {
                $risposte[strtolower(trim($parti[0]))] = trim($parti[1]);
            }

            return strlen($riga);
        };

        $curl = curl_init();
        curl_setopt_array($curl, $opzioni);
        $testo = curl_exec($curl);
        if (!is_string($testo)) {
            $errore = curl_error($curl);
            curl_close($curl);
            throw new ErroreUSign('Impossibile contattare U-Sign: ' . ($errore !== '' ? $errore : 'errore di rete') . '.');
        }
        $stato = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return new RispostaHttp($stato, $testo, $risposte);
    }

    /**
     * Le opzioni di curl per una richiesta (pubblico perché le prove le controllino senza rete).
     *
     * @param list<string> $intestazioni
     * @param string|array<string, string|\CURLStringFile>|null $corpo
     * @return array<int, mixed>
     */
    public function opzioni(
        string $metodo,
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $intestazioni,
        string|array|null $corpo,
    ): array {
        $opzioni = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT => $this->timeout,
            // «Expect:» vuota: con i file grandi curl aspetterebbe un «100 Continue» che non tutti i server mandano
            CURLOPT_HTTPHEADER => [...$intestazioni, 'Expect:'],
        ];
        if ($corpo !== null) {
            $opzioni[CURLOPT_POSTFIELDS] = $corpo;
        }

        return $opzioni;
    }
}
