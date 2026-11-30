<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * Un trasporto che ne avvolge un altro e racconta ogni chiamata: metodo, percorso, stato HTTP, Content-Type e corpo della
 * risposta. Serve a vedere come risponde davvero il servizio. Quello che scrive si può incollare in una richiesta d'aiuto: token
 * di processo e indirizzi email sono mascherati; le intestazioni della richiesta (hanno le credenziali), il corpo inviato e il
 * contenuto dei file non si scrivono mai.
 */
final class TrasportoRegistrato implements Trasporto
{
    private const MAX_CORPO = 4000;
    private const BYTE_DEL_BINARIO = 16;

    /** @var array<string, true> i token visti finora, da nascondere ovunque ricompaiano */
    private array $token = [];

    private readonly \Closure $scrivi;

    /** @param ?\Closure(string): void $scrivi dove vanno le righe; senza, sullo standard output */
    public function __construct(private readonly Trasporto $interno, ?\Closure $scrivi = null)
    {
        $this->scrivi = $scrivi ?? static function (string $riga): void {
            echo $riga, "\n";
        };
    }

    public function richiesta(
        string $metodo,
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $intestazioni = [],
        string|array|null $corpo = null,
    ): RispostaHttp {
        $this->imparaDallaRichiesta($metodo, $url, $corpo);
        $percorso = (string) preg_replace('~^[a-z]+://[^/]*~i', '', $url);
        ($this->scrivi)('> ' . $metodo . ' ' . $this->maschera(rawurldecode($percorso)));
        // Del multipart solo i nomi dei campi
        if (is_array($corpo)) {
            ($this->scrivi)('  campi inviati (multipart): ' . implode(', ', array_keys($corpo)));
        }

        try {
            $risposta = $this->interno->richiesta($metodo, $url, $intestazioni, $corpo);
        } catch (\Throwable $e) {
            ($this->scrivi)('< nessuna risposta: ' . $this->maschera($e->getMessage()));
            throw $e;
        }

        $this->imparaDallaRisposta($url, $risposta);
        $tipo = $risposta->intestazioni['content-type'] ?? '';
        ($this->scrivi)('< HTTP ' . $risposta->stato . ' · Content-Type: ' . ($tipo !== '' ? $tipo : '(assente)'));
        // Un redirect non si segue: almeno si vede dove porterebbe (di solito alla pagina di accesso)
        if ($risposta->stato >= 300 && $risposta->stato < 400 && ($dove = $risposta->intestazioni['location'] ?? '') !== '') {
            ($this->scrivi)('  Location: ' . $this->maschera($dove));
        }
        ($this->scrivi)($this->descrivi($risposta->corpo, $tipo));

        return $risposta;
    }

    /** Il testo senza i token visti (né ciò che ne ha la forma) e con gli indirizzi email ridotti a «ab…@dominio». */
    public function maschera(string $testo): string
    {
        return self::mascheraCodiceFiscale(self::mascheraEmail(ErroreUSign::maschera($testo, array_map('strval', array_keys($this->token)))));
    }

    /** Di ogni codice fiscale italiano (16 caratteri, anche dentro un alias come «CINECA_…») restano le prime 3 lettere. */
    public static function mascheraCodiceFiscale(string $testo): string
    {
        return preg_replace(
            '~(?<![A-Z0-9])([A-Z]{3})[A-Z]{3}[0-9LMNPQRSTUV]{2}[A-Z][0-9LMNPQRSTUV]{2}[A-Z][0-9LMNPQRSTUV]{3}[A-Z](?![A-Z0-9])~i',
            '$1…',
            $testo,
        ) ?? '(testo non mostrato: non è stato possibile mascherarlo)';
    }

    /** Di ogni indirizzo email (anche scritto con %40) restano i primi 2 caratteri e il dominio. */
    public static function mascheraEmail(string $testo): string
    {
        // Il «guarda indietro» fa partire la ricerca solo dall'inizio di una parola: sui testi lunghi non diventa quadratica
        $lettere = '[\p{L}\p{N}._%+\'\-]';

        return preg_replace_callback(
            '~(?<!' . $lettere . ')(' . $lettere . '+)(?:@|%40)([\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)*)~u',
            static fn (array $m): string => preg_replace('~^(.{2}).*~su', '$1', $m[1]) . '…@' . $m[2],
            $testo,
        ) ?? '(testo non mostrato: non è stato possibile mascherarlo)';
    }

    /** I token che stanno nell'indirizzo o nel corpo JSON che si manda. */
    private function imparaDallaRichiesta(string $metodo, #[\SensitiveParameter] string $url, mixed $corpo): void
    {
        $schema = '~/api/public/(?:upload|downloadFile|process/(?:step|link|status|files)'
            . ($metodo === 'DELETE' ? '|process' : '') . ')/([^/?#]+)~';
        if (preg_match($schema, $url, $m) === 1) {
            $this->impara(rawurldecode($m[1]));
        }
        if (is_string($corpo)) {
            $this->imparaDalJson(json_decode($corpo, true));
        }
    }

    /** I token che il servizio nomina nella risposta; quello di createProcess arriva in «message». */
    private function imparaDallaRisposta(#[\SensitiveParameter] string $url, RispostaHttp $risposta): void
    {
        $json = json_decode($risposta->corpo, true);
        $this->imparaDalJson($json);
        if (!str_ends_with($url, '/api/public/createProcess') || !is_array($json) || !is_string($json['message'] ?? null)) {
            return;
        }
        $messaggio = trim($json['message']);
        $codice = is_numeric($json['code'] ?? null) ? (int) $json['code'] : $risposta->stato;
        if ($codice >= 200 && $codice < 300 && preg_match('~^[^\s/?#]+$~', $messaggio) === 1) {
            $this->impara($messaggio);
        }
    }

    private function imparaDalJson(mixed $json): void
    {
        if (!is_array($json)) {
            return;
        }
        foreach ($json as $chiave => $valore) {
            if ($chiave === 'token' && is_string($valore)) {
                $this->impara($valore);
            } elseif ($chiave === 'tokens' && is_array($valore)) {
                array_map(fn (mixed $t) => is_string($t) ? $this->impara($t) : null, $valore);
            } else {
                $this->imparaDalJson($valore);
            }
        }
    }

    private function impara(#[\SensitiveParameter] string $token): void
    {
        // Una stringa cortissima non è un token, e nasconderla renderebbe illeggibile il resto
        if (strlen($token) >= 6) {
            $this->token[$token] = true;
        }
    }

    private function descrivi(string $corpo, string $tipo): string
    {
        if ($corpo === '') {
            return '  (corpo vuoto)';
        }
        if ($this->binario($corpo, $tipo)) {
            return '  (binario: ' . strlen($corpo) . ' byte; primi byte: '
                . implode(' ', str_split(bin2hex(substr($corpo, 0, self::BYTE_DEL_BINARIO)), 2)) . ')';
        }
        // Prima si maschera e poi si taglia: un token o un indirizzo spezzato dal taglio non si riconoscerebbe più
        $testo = $this->maschera($corpo);
        if (preg_match('/^.{' . self::MAX_CORPO . '}(?=.)/su', $testo, $m) === 1) {
            $testo = $m[0] . ' … (tagliato; la risposta è di ' . strlen($corpo) . ' byte)';
        }

        return $testo;
    }

    private function binario(string $corpo, string $tipo): bool
    {
        if (preg_match('//u', $corpo) !== 1 || str_starts_with($corpo, '%PDF-') || preg_match('/[\x00-\x08\x0B\x0E-\x1F]/', $corpo) === 1) {
            return true;
        }

        // Un errore in JSON (o una pagina) si legge anche se arriva dichiarato come file
        return preg_match('~octet-stream|pdf|pkcs7|zip~i', $tipo) === 1 && !in_array(ltrim($corpo)[0] ?? '', ['{', '[', '<'], true);
    }
}
