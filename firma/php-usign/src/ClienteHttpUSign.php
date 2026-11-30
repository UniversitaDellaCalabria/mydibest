<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * Il cliente vero dell'API REST di U-Sign (`<base>/api/public/…`), con Basic Auth su ogni chiamata (anche dove le guide
 * non la chiedono). Le risposte si leggono in modo tollerante: «code» numero o stringa, «message» testo o struttura,
 * errori di Spring, HTTP 200 con un errore nel corpo.
 */
final class ClienteHttpUSign implements ClienteUSign
{
    private readonly Trasporto $trasporto;

    public function __construct(
        private readonly ConfigUSign $config,
        #[\SensitiveParameter] private readonly string $password,
        ?Trasporto $trasporto = null,
    ) {
        $manca = $config->incompleta() ?? ($password === '' ? 'Manca la password.' : null);
        if ($manca !== null) {
            throw new ErroreUSign($manca);
        }
        $this->trasporto = $trasporto ?? new TrasportoCurl();
    }

    public function creaProcesso(RichiestaProcesso $richiesta): string
    {
        $json = $this->json('POST', 'createProcess', $richiesta->perJson());
        $token = is_string($json['message'] ?? null) ? trim($json['message']) : '';
        if ($token === '' || preg_match('~[\s/?#]~', $token) === 1) {
            throw new ErroreUSign('U-Sign non ha restituito il token del processo creato.');
        }

        return $token;
    }

    public function caricaFile(#[\SensitiveParameter] string $token, FileDaFirmare $file): FileCaricato
    {
        $json = $this->json('POST', 'upload/' . $this->segmento($token), multipart: [
            'file' => new \CURLStringFile($file->dati, $file->nome, $file->tipoMime()),
            'typeFirma' => $file->tipoFirma,
            'isChild' => $file->figlio ? 'true' : 'false',
            'flMarcaTemporale' => $file->marcaTemporale ? 'true' : 'false',
        ], token: [$token]);

        $id = $json['message'] ?? null;
        if (is_array($id)) {
            $id = reset($id);
        }
        if ((!is_string($id) && !is_int($id)) || (string) $id === '') {
            throw new ErroreUSign('U-Sign non ha restituito l\'identificativo del file caricato.');
        }
        $avviso = $json['description'] ?? null;

        return new FileCaricato((string) $id, is_string($avviso) && trim($avviso) !== '' ? trim($avviso) : null);
    }

    public function assegna(#[\SensitiveParameter] string $token): void
    {
        $this->json('PUT', 'process/step/' . $this->segmento($token), ['step' => 'sent-to-user'], token: [$token]);
    }

    public function link(#[\SensitiveParameter] string $token): string
    {
        $json = $this->json('GET', 'process/link/' . $this->segmento($token), token: [$token]);
        // La guida lo mette in «message»; la pre-produzione (30/11/2026) lo manda in «description», con code "200" stringa
        $link = '';
        foreach (['message', 'description'] as $campo) {
            if (is_string($json[$campo] ?? null) && str_starts_with(strtolower(trim($json[$campo])), 'https://')) {
                $link = trim($json[$campo]);
                break;
            }
        }
        // Il link finisce in un redirect: si accetta solo https
        if (preg_match('~^https://[^\s"<>]+$~i', $link) !== 1) {
            throw new ErroreUSign('U-Sign non ha restituito un indirizzo valido per firmare.');
        }

        return $link;
    }

    public function stato(#[\SensitiveParameter] string $token): StatoProcesso
    {
        $json = $this->json('GET', 'process/status/' . $this->segmento($token), token: [$token]);
        if (!is_string($json['status'] ?? null)) {
            throw new ErroreUSign('U-Sign non ha detto in che stato è il processo.');
        }

        return StatoProcesso::daRisposta($token, $json);
    }

    public function stati(#[\SensitiveParameter] array $token): array
    {
        if ($token === []) {
            return [];
        }
        $token = array_values($token);
        $json = $this->json('POST', 'process/status', ['tokens' => $token], token: $token);
        $voci = $json['statuses'] ?? $json['message']['statuses'] ?? null;
        if (!is_array($voci)) {
            throw new ErroreUSign('U-Sign non ha restituito l\'elenco degli stati.');
        }

        $esito = [];
        foreach ($token as $t) {
            $esito[$t] = new StatoProcesso($t, StatoProcesso::SCONOSCIUTO, '');
        }
        // Le voci in errore non hanno il token: restano SCONOSCIUTO, come i token a cui U-Sign non risponde
        foreach ($voci as $voce) {
            $t = is_array($voce) ? ($voce['token'] ?? null) : null;
            if (is_string($t) && isset($esito[$t]) && is_string($voce['status'] ?? null)) {
                $esito[$t] = StatoProcesso::daRisposta($t, $voce);
            }
        }

        return $esito;
    }

    public function file(#[\SensitiveParameter] string $token): array
    {
        $json = $this->json('GET', 'process/files/' . $this->segmento($token), token: [$token]);
        $voci = $json['message'] ?? null;
        if (!is_array($voci)) {
            throw new ErroreUSign('U-Sign non ha restituito l\'elenco dei file del processo.');
        }

        $file = [];
        foreach ($voci as $voce) {
            if (is_array($voce) && ($f = FileProcesso::daRisposta($voce)) !== null) {
                $file[] = $f;
            }
        }

        return $file;
    }

    public function scarica(#[\SensitiveParameter] string $token, string $fileId): string
    {
        $risposta = $this->invia(
            'GET',
            'downloadFile/' . $this->segmento($token) . '?fileId=' . rawurlencode($fileId),
            token: [$token],
        );
        $corpo = $risposta->corpo;

        // Un errore arriva come JSON {message, description, code}, anche con HTTP 200
        $json = str_starts_with(ltrim(substr($corpo, 0, 64)), '{') ? json_decode($corpo, true) : null;
        $erroreNelCorpo = is_array($json) && isset($json['code']) && (isset($json['message']) || isset($json['description']));
        if ($risposta->stato < 200 || $risposta->stato >= 300 || $erroreNelCorpo) {
            $this->controlla($risposta, is_array($json) ? $json : null, [$token]);
            throw new ErroreUSign('U-Sign non ha consegnato il file (HTTP ' . $risposta->stato . ').', $risposta->stato);
        }
        if ($corpo === '') {
            throw new ErroreUSign('U-Sign ha consegnato un file vuoto.', $risposta->stato);
        }
        if (str_contains(strtolower($risposta->intestazioni['content-type'] ?? ''), 'text/html')) {
            throw new ErroreUSign('Al posto del file è arrivata una pagina web: controlla l\'indirizzo del servizio.', $risposta->stato);
        }

        return $corpo;
    }

    public function elimina(#[\SensitiveParameter] string $token): void
    {
        $this->json('DELETE', 'process/' . $this->segmento($token), token: [$token]);
    }

    public function notifica(#[\SensitiveParameter] string $token): void
    {
        $this->segmento($token);
        $this->json('POST', 'process/notifyAssignedUser', ['token' => $token], token: [$token]);
    }

    public function utente(string $email): ?UtenteUSign
    {
        $email = trim($email);
        if ($email === '') {
            return null;
        }
        $risposta = $this->invia('GET', 'users/userInfo/' . rawurlencode($email));
        $json = $this->decodifica($risposta);

        // «Utente non trovato» è il 404 dell'API (corpo vuoto o {"code":404}). Il 404 di Spring o di Tomcat ha un «path»
        // o è una pagina HTML: vuol dire indirizzo sbagliato, e deve restare un errore.
        $codice = is_numeric($json['code'] ?? null) ? (int) $json['code'] : $risposta->stato;
        if ($codice === 404 && !isset($json['path']) && ($json !== null || trim($risposta->corpo) === '')) {
            return null;
        }
        $this->controlla($risposta, $json, []);

        $dati = $json['message'] ?? $json;
        if (is_string($dati)) {
            $dati = json_decode($dati, true);
        }
        if (!is_array($dati) || (!isset($dati['mail']) && !isset($dati['username']))) {
            throw new ErroreUSign('U-Sign ha risposto con dati dell\'utente non riconosciuti.', $risposta->stato);
        }

        return UtenteUSign::daRisposta($dati);
    }

    /** La password non deve comparire in un var_dump o in un log dell'oggetto */
    public function __debugInfo(): array
    {
        return ['urlBase' => $this->config->urlBase, 'utente' => $this->config->utente];
    }

    private function segmento(#[\SensitiveParameter] string $token): string
    {
        if (trim($token) === '') {
            throw new ErroreUSign('Manca il token del processo.');
        }

        return rawurlencode($token);
    }

    /**
     * Chiamata con risposta JSON: restituisce il corpo se è un successo, altrimenti lancia ErroreUSign.
     *
     * @param ?array<string, mixed> $dati corpo JSON
     * @param ?array<string, string|\CURLStringFile> $multipart
     * @param list<string> $token da mascherare nei messaggi d'errore
     * @return array<array-key, mixed>
     */
    private function json(
        string $metodo,
        #[\SensitiveParameter] string $percorso,
        #[\SensitiveParameter] ?array $dati = null,
        ?array $multipart = null,
        #[\SensitiveParameter] array $token = [],
    ): array {
        $risposta = $this->invia($metodo, $percorso, $dati, $multipart, $token);
        $json = $this->decodifica($risposta);
        $this->controlla($risposta, $json, $token);

        return $json ?? [];
    }

    /**
     * @param ?array<string, mixed> $dati
     * @param ?array<string, string|\CURLStringFile> $multipart
     * @param list<string> $token
     */
    private function invia(
        string $metodo,
        #[\SensitiveParameter] string $percorso,
        #[\SensitiveParameter] ?array $dati = null,
        ?array $multipart = null,
        #[\SensitiveParameter] array $token = [],
    ): RispostaHttp {
        $intestazioni = [
            'Authorization: Basic ' . base64_encode($this->config->utente . ':' . $this->password),
            'Accept: application/json, */*',
        ];
        $corpo = $multipart;
        if ($dati !== null) {
            $intestazioni[] = 'Content-Type: application/json';
            $corpo = json_encode($dati, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }

        try {
            return $this->trasporto->richiesta($metodo, $this->config->urlBase . 'api/public/' . $percorso, $intestazioni, $corpo);
        } catch (\Exception $e) {
            // Eccezione nuova, senza «previous»: quella originale può contenere l'indirizzo con il token
            $testo = $e instanceof ErroreUSign ? $e->getMessage() : 'Impossibile contattare U-Sign: ' . $e->getMessage();
            throw new ErroreUSign(ErroreUSign::maschera($testo, $token));
        }
    }

    /** @return ?array<array-key, mixed> null se il corpo non è un oggetto o un elenco JSON */
    private function decodifica(RispostaHttp $risposta): ?array
    {
        $json = json_decode($risposta->corpo, true, 64, JSON_BIGINT_AS_STRING);

        return is_array($json) ? $json : null;
    }

    /**
     * @param ?array<array-key, mixed> $json
     * @param list<string> $token
     * @throws ErroreUSign se la risposta è un errore
     */
    private function controlla(RispostaHttp $risposta, ?array $json, #[\SensitiveParameter] array $token): void
    {
        $http = $risposta->stato;
        $httpOk = $http >= 200 && $http < 300;
        $codice = is_numeric($json['code'] ?? null) ? (int) $json['code'] : null;
        // Forma di Spring: {timestamp, status: 401, error, message, path}, senza «code»
        if ($codice === null && isset($json['error']) && is_numeric($json['status'] ?? null)) {
            $codice = (int) $json['status'];
        }
        $corpoOk = $codice === null || ($codice >= 200 && $codice < 300);

        if ($httpOk && $corpoOk) {
            if ($json === null) {
                throw new ErroreUSign('Risposta non riconosciuta da U-Sign (HTTP ' . $http . '): controlla l\'indirizzo del servizio.', $http);
            }

            return;
        }

        $testo = static fn (mixed $v): string => match (true) {
            $v === null => '',
            is_scalar($v) => (string) $v,
            default => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
        $messaggio = $testo($json['message'] ?? null);
        $descrizione = $testo($json['description'] ?? $json['error'] ?? null);

        throw ErroreUSign::daRisposta($corpoOk ? $http : $codice, $messaggio, $descrizione, $token);
    }
}
