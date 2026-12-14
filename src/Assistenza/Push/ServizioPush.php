<?php

declare(strict_types=1);

namespace App\Assistenza\Push;

use App\Assistenza\Costanti;
use App\Core\Orologio;
use App\Portale\AvvisiRicevuti;
use App\Portale\CategorieAvvisi;

/**
 * Le notifiche a finestrella: chi le accetta si iscrive dal suo browser (operatori dalla pagina Assistenza, chi chiede aiuto dalla chat) e poi riceve un
 * avviso a ogni novità, anche con il sito chiuso. Gli operatori vedono chi scrive e le prime parole; chi chiede aiuto riceve solo «hai una risposta», senza
 * il testo (può contenere dati personali e finirebbe nel centro notifiche del computer). Se le chiavi VAPID mancano non succede nulla e restano le email.
 */
final class ServizioPush
{
    /** Quanto il servizio push conserva un avviso di email o «Da fare» se il dispositivo non è raggiungibile. */
    public const UN_GIORNO = 86400;

    /** Quanti caratteri del messaggio si mostrano nella finestrella dell'operatore. */
    private const ANTEPRIMA = 90;

    public function __construct(private InvioPush $invio, private SottoscrizioniRepository $repo, private ChiaviVapid $chiavi, private Orologio $orologio, private ?AvvisiRicevuti $ricevuti = null)
    {
    }

    public function attivo(): bool
    {
        return $this->invio->attivo();
    }

    public function chiavePubblica(): string
    {
        return $this->chiavi->pubblica();
    }

    private function adesso(): string
    {
        return $this->orologio->adesso()->format('Y-m-d H:i:s');
    }

    /**
     * Controlla i dati che il browser manda (l'oggetto «subscription» già in forma di array) e li riduce a quelli che servono.
     *
     * L'app Android manda solo {endpoint: «fcm:<token>»}: niente chiavi.
     *
     * @param array<string, mixed> $dati
     * @return array{endpoint: string, p256dh: string, auth: string}|null
     */
    public static function sottoscrizioneValida(array $dati): ?array
    {
        $endpoint = (string) ($dati['endpoint'] ?? '');
        if (str_starts_with($endpoint, InvioFcm::PREFISSO)) {
            return InvioFcm::recapitoValido($endpoint) ? ['endpoint' => $endpoint, 'p256dh' => '', 'auth' => ''] : null;
        }
        $chiavi = (array) ($dati['keys'] ?? $dati);
        $p256dh = (string) ($chiavi['p256dh'] ?? '');
        $auth = (string) ($chiavi['auth'] ?? '');
        if (!preg_match('#^https://[^\s/]+/\S{8,}$#', $endpoint) || strlen($endpoint) > 1000 || strlen(CurvaEc::b64uDecodifica($p256dh)) !== 65 || strlen(CurvaEc::b64uDecodifica($auth)) < 16 || strlen($auth) > 40) {
            return null;
        }

        return ['endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth];
    }

    /**
     * Il recapito da salvare, oppure perché non si può.
     *
     * @param array<string, mixed> $dati
     * @return array{0: array{endpoint: string, p256dh: string, auth: string}|null, 1: string|null}
     */
    private function recapito(array $dati): array
    {
        if (!$this->attivo()) {
            return [null, 'Le notifiche non sono ancora attive sul server.'];
        }
        $s = self::sottoscrizioneValida($dati);
        if ($s === null) {
            return [null, 'Il browser non ha dato un recapito valido: riprova.'];
        }
        if (str_starts_with($s['endpoint'], InvioFcm::PREFISSO) && !$this->invio->fcmAttivo()) {
            return [null, 'Le notifiche sul telefono non sono ancora attive sul server.'];
        }

        return [$s, null];
    }

    /**
     * L'operatore accetta le notifiche su questo browser. Ritorna l'errore o null.
     *
     * @param array<string, mixed> $dati
     */
    public function iscriviOperatore(int $utenteId, array $dati, string $agente): ?string
    {
        [$s, $errore] = $this->recapito($dati);
        if ($s === null) {
            return $errore;
        }
        $this->repo->eliminaPersonali($s['endpoint'], $utenteId); // il browser segue chi lo usa adesso
        $this->repo->salva($s, SottoscrizioniRepository::OPERATORE, $utenteId, null, $agente, $this->adesso());
        $this->lasciaIlBrowserDelTelefono($s['endpoint'], $utenteId, SottoscrizioniRepository::OPERATORE);

        return null;
    }

    /**
     * Chi ha chiesto aiuto accetta di essere avvisato delle risposte a questa chat. Ritorna l'errore o null.
     *
     * @param array<string, string|null> $conv
     * @param array<string, mixed> $dati
     */
    public function iscriviUtente(array $conv, array $dati, string $agente): ?string
    {
        [$s, $errore] = $this->recapito($dati);
        if ($s === null) {
            return $errore;
        }
        $this->repo->salva($s, SottoscrizioniRepository::UTENTE, $conv['utente_id'] !== null ? (int) $conv['utente_id'] : null, (int) $conv['id'], $agente, $this->adesso());
        $this->lasciaIlBrowserDelTelefono($s['endpoint'], (int) $conv['utente_id'], SottoscrizioniRepository::UTENTE);

        return null;
    }

    /**
     * La persona attiva gli avvisi sul dispositivo per i compiti urgenti (profilo). Ritorna l'errore o null.
     *
     * @param array<string, mixed> $dati
     */
    public function iscriviPersona(int $utenteId, array $dati, string $agente): ?string
    {
        [$s, $errore] = $this->recapito($dati);
        if ($s === null) {
            return $errore;
        }
        $this->repo->eliminaPersonali($s['endpoint'], $utenteId); // il browser segue chi lo usa adesso
        $this->repo->salva($s, SottoscrizioniRepository::PERSONA, $utenteId, null, $agente, $this->adesso());
        $this->lasciaIlBrowserDelTelefono($s['endpoint'], $utenteId, SottoscrizioniRepository::PERSONA);

        return null;
    }

    /** Questo browser è iscritto agli avvisi dei compiti per quella persona? */
    public function iscrittoPersona(string $endpoint, int $utenteId): bool
    {
        $s = $this->repo->perEndpoint($endpoint, SottoscrizioniRepository::PERSONA);

        return $s !== null && (int) $s['utente_id'] === $utenteId;
    }

    /** Il token del telefono è cambiato: le iscrizioni della persona passano dal vecchio recapito «fcm:» al nuovo. */
    public function rinnova(int $utenteId, string $vecchio, string $nuovo): void
    {
        if ($utenteId > 0 && $vecchio !== $nuovo && InvioFcm::recapitoValido($vecchio) && InvioFcm::recapitoValido($nuovo)) {
            $this->repo->eliminaPersonali($nuovo, $utenteId); // il telefono segue chi lo usa adesso
            $this->repo->cambiaRecapito($vecchio, $nuovo, $utenteId);
            foreach ([SottoscrizioniRepository::PERSONA, SottoscrizioniRepository::OPERATORE, SottoscrizioniRepository::UTENTE] as $ruolo) {
                if ((int) ($this->repo->perEndpoint($nuovo, $ruolo)['utente_id'] ?? 0) === $utenteId) {
                    $this->lasciaIlBrowserDelTelefono($nuovo, $utenteId, $ruolo);
                }
            }
        }
    }

    /** Iscritto con l'app: il Web Push che la stessa persona aveva su Android per quel ruolo si toglie (vedi il repository). */
    private function lasciaIlBrowserDelTelefono(string $endpoint, int $utenteId, string $ruolo): void
    {
        if ($utenteId > 0 && str_starts_with($endpoint, InvioFcm::PREFISSO)) {
            if ($ruolo === SottoscrizioniRepository::OPERATORE) {
                $this->repo->passaSceltePerOperatoreDaAndroid($utenteId, $endpoint);
            }
            $this->repo->eliminaWebDiAndroid($utenteId, $ruolo);
        }
    }

    /** Persone con almeno un dispositivo iscritto agli avvisi dei compiti, con l'ultimo invio ('' se mai). @return array<int, string> id utente => ultimo invio */
    public function personeIscritte(): array
    {
        $out = [];
        foreach ($this->repo->persone() as $r) {
            $id = (int) $r['utente_id'];
            $out[$id] = max($out[$id] ?? '', (string) ($r['ultimo_invio_il'] ?? ''));
        }

        return $out;
    }

    /**
     * Un avviso per la persona (tutti i suoi dispositivi iscritti). Ritorna quanti ne sono partiti; niente se ha spento quella categoria.
     * L'avviso si scrive anche nel suo elenco (AvvisiRicevuti), che abbia o no dei dispositivi.
     *
     * @param string $tag con lo stesso tag la notifica nuova sostituisce la precedente sul dispositivo
     * @param string $urgenza very-low, low, normal o high
     * @param int $ttl per quanti secondi il servizio push la conserva se il dispositivo non è raggiungibile
     * @param string $categoria una di CategorieAvvisi: quelle spegnibili seguono la scelta della persona, le altre arrivano sempre
     */
    public function avvisaPersona(int $utenteId, string $titolo, string $corpo, string $link, string $tag = 'da-fare', string $urgenza = 'normal', int $ttl = 3600, string $categoria = 'da_fare'): int
    {
        if (CategorieAvvisi::siPuoSpegnere($categoria) && $this->repo->spenta($utenteId, $categoria)) {
            return 0;
        }

        return $this->manda($this->repo->perUtente($utenteId, SottoscrizioniRepository::PERSONA), $this->nellElenco($utenteId, $categoria, ['titolo' => $titolo, 'corpo' => $corpo, 'url' => $link, 'tag' => $tag]), $categoria, $urgenza, $ttl);
    }

    /**
     * Scrive l'avviso nell'elenco della persona e aggiunge al messaggio il suo numero («avviso»): l'app, a notifica toccata, lo segna letto.
     *
     * @param array<string, string> $messaggio titolo, corpo, url, tag
     * @return array<string, string>
     */
    private function nellElenco(int $utenteId, string $categoria, array $messaggio): array
    {
        $id = $this->ricevuti?->registra($utenteId, $categoria, $messaggio['titolo'], $messaggio['corpo'], $messaggio['url'], $messaggio['tag']) ?? 0;

        return $id > 0 ? $messaggio + ['avviso' => (string) $id] : $messaggio;
    }

    /** La persona ha almeno un dispositivo iscritto per quel ruolo? */
    public function haDispositivo(int $utenteId, string $ruolo = SottoscrizioniRepository::PERSONA): bool
    {
        return $this->repo->perUtente($utenteId, $ruolo) !== [];
    }

    /** Le categorie che la persona ha spento. @return list<string> */
    public function categorieSpente(int $utenteId): array
    {
        return array_values(array_filter($this->repo->spente($utenteId), static fn (string $c): bool => CategorieAvvisi::siPuoSpegnere($c)));
    }

    /** La scelta della persona per una categoria: vale per tutti i suoi dispositivi. Ritorna l'errore o null. */
    public function scegliCategoria(int $utenteId, string $categoria, bool $attiva): ?string
    {
        if ($utenteId <= 0 || !CategorieAvvisi::siPuoSpegnere($categoria)) {
            return 'Questa notifica non si può cambiare.';
        }
        $this->repo->scegliCategoria($utenteId, $categoria, $attiva);

        return null;
    }

    /** Il promemoria «Da fare» di oggi è già arrivato alla persona? */
    public function promemoriaFattoOggi(int $utenteId): bool
    {
        return $this->repo->promemoriaDelGiorno($utenteId, substr($this->adesso(), 0, 10));
    }

    public function segnaPromemoria(int $utenteId): void
    {
        $this->repo->segnaPromemoria($utenteId, substr($this->adesso(), 0, 10));
    }

    /** Toglie da questo browser il recapito di QUEL ruolo (gli altri restano). Con $soloDiUtente si toglie solo il proprio. */
    public function disiscrivi(string $endpoint, string $ruolo, ?int $soloDiUtente = null): void
    {
        $s = $this->repo->perEndpoint($endpoint, $ruolo);
        if ($s !== null && ($soloDiUtente === null || (int) $s['utente_id'] === $soloDiUtente)) {
            $this->repo->eliminaPerEndpointERuolo($endpoint, $ruolo);
        }
    }

    /** Il browser ha ancora qualche ruolo? Se sì non va disiscritto dal servizio push: smetterebbero di arrivare anche gli altri avvisi. */
    public function inUso(string $endpoint): bool
    {
        return $this->repo->presente($endpoint);
    }

    /** Su questo browser è entrata la persona $utenteId: gli avvisi personali e da operatore di chi c'era prima si tolgono. */
    public function entraPersona(string $endpoint, int $utenteId): void
    {
        $this->repo->eliminaPersonali($endpoint, $utenteId);
    }

    /** Chi ha chiesto aiuto toglie il recapito di questo browser: solo se è legato alla sua conversazione. @param array<string, string|null> $conv */
    public function disiscriviUtente(array $conv, string $endpoint): void
    {
        $s = $this->repo->perEndpoint($endpoint, SottoscrizioniRepository::UTENTE);
        if ($s !== null && (int) $s['conversazione_id'] === (int) $conv['id']) {
            $this->repo->eliminaPerEndpointERuolo($endpoint, SottoscrizioniRepository::UTENTE);
        }
    }

    /** Questo browser è iscritto per questa conversazione? @param array<string, string|null> $conv */
    public function iscrittoUtente(array $conv, string $endpoint): bool
    {
        $s = $this->repo->perEndpoint($endpoint, SottoscrizioniRepository::UTENTE);

        return $s !== null && (int) $s['conversazione_id'] === (int) $conv['id'];
    }

    /** Questo browser è iscritto (per quell'operatore)? */
    public function iscrittoOperatore(string $endpoint, int $utenteId): bool
    {
        $s = $this->repo->perEndpoint($endpoint, SottoscrizioniRepository::OPERATORE);

        return $s !== null && (int) $s['utente_id'] === $utenteId;
    }

    /**
     * Preferenze dell'operatore: silenzia per N minuti (0 = riattiva) e solo le chat in carico a lui.
     *
     * @return array{silenzia_fino: ?string, solo_mie: bool}
     */
    public function preferenze(int $utenteId, int $silenziaMinuti, bool $soloMie): array
    {
        $fino = $silenziaMinuti > 0 ? $this->orologio->adesso()->modify('+' . min($silenziaMinuti, 24 * 60) . ' minutes')->format('Y-m-d H:i:s') : null;
        $this->repo->preferenze($utenteId, $fino, $soloMie);

        return ['silenzia_fino' => $fino, 'solo_mie' => $soloMie];
    }

    /** Cambia solo «solo le chat in carico a me»: il silenzio in corso resta com'è. */
    public function soloMie(int $utenteId, bool $soloMie): void
    {
        $this->repo->preferenze($utenteId, $this->leggiPreferenze($utenteId)['silenzia_fino'], $soloMie);
    }

    /** Le preferenze di un operatore (da uno dei suoi browser). @return array{silenzia_fino: ?string, solo_mie: bool} */
    public function leggiPreferenze(int $utenteId): array
    {
        $s = $this->repo->perUtente($utenteId, SottoscrizioniRepository::OPERATORE)[0] ?? null;
        $fino = $s && $s['silenzia_fino'] !== null && strtotime((string) $s['silenzia_fino']) > $this->orologio->adesso()->getTimestamp() ? (string) $s['silenzia_fino'] : null;

        return ['silenzia_fino' => $fino, 'solo_mie' => $s !== null && (int) $s['solo_mie'] === 1];
    }

    /**
     * Manda un messaggio a un elenco di recapiti: elimina quelli scaduti (con tutti i loro ruoli) e conta gli errori degli altri. Ritorna quanti sono partiti.
     *
     * @param list<array<string, string|null>> $recapiti
     * @param array<string, mixed> $messaggio titolo, corpo, url, tag
     * @param string $categoria una di CategorieAvvisi (il canale dell'app Android)
     */
    private function manda(array $recapiti, array $messaggio, string $categoria, string $urgenza = 'normal', int $ttl = 3600): int
    {
        $json = (string) json_encode($messaggio, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $n = 0;
        foreach ($recapiti as $r) {
            $e = $this->invio->invia(['endpoint' => (string) $r['endpoint'], 'p256dh' => (string) $r['p256dh'], 'auth' => (string) $r['auth']], $json, $ttl, $urgenza, $categoria);
            if ($e['scaduta']) {
                $this->repo->eliminaPerEndpoint((string) $r['endpoint']);
            } elseif (empty($e['nostro'])) { // un guasto del portale non fa perdere il recapito dopo cinque avvisi
                $this->repo->esito((int) $r['id'], $e['ok'], $this->adesso());
            }
            $n += $e['ok'] ? 1 : 0;
        }

        return $n;
    }

    /** @param array<string, string|null> $r */
    private function silenziato(array $r): bool
    {
        return $r['silenzia_fino'] !== null && strtotime((string) $r['silenzia_fino']) > $this->orologio->adesso()->getTimestamp();
    }

    private static function anteprima(string $testo): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', $testo));

        return mb_strlen($t) > self::ANTEPRIMA ? mb_substr($t, 0, self::ANTEPRIMA - 1) . '…' : $t;
    }

    /**
     * Una chat nuova da prendere, o un messaggio in una chat che nessuno ha ancora preso: lo sentono tutti gli operatori che non hanno silenziato
     * e che non hanno scelto «solo le mie chat». Se è indicato $ammesso (id utente → vero/falso) li sente solo chi può vedere quella chat.
     *
     * @param array<string, string|null> $conv
     */
    public function avvisaOperatori(array $conv, string $testo, string $link, bool $nuova, ?callable $ammesso = null): int
    {
        $recapiti = array_filter($this->repo->operatori(), fn(array $r) => !$this->silenziato($r) && (int) $r['solo_mie'] === 0 && ($ammesso === null || $ammesso((int) $r['utente_id'])));

        return $this->manda(array_values($recapiti), [
            'titolo' => $nuova ? 'Nuova richiesta di assistenza' : 'Nuovo messaggio da prendere', 'corpo' => $conv['nome'] . ' · ' . Costanti::nomeArgomento((string) $conv['argomento']) . ': ' . self::anteprima($testo),
            'url' => $link, 'tag' => 'assistenza-' . $conv['id'],
        ], CategorieAvvisi::ASSISTENZA, 'high');
    }

    /**
     * Un messaggio nella chat in carico a un operatore: lo sente lui (tutti i suoi browser), se non ha silenziato.
     *
     * @param array<string, string|null> $conv
     */
    public function avvisaOperatore(int $operatoreId, array $conv, string $testo, string $link): int
    {
        $recapiti = array_filter($this->repo->perUtente($operatoreId, SottoscrizioniRepository::OPERATORE), fn(array $r) => !$this->silenziato($r));

        return $this->manda(array_values($recapiti), [
            'titolo' => 'Messaggio da ' . $conv['nome'], 'corpo' => self::anteprima($testo), 'url' => $link, 'tag' => 'assistenza-' . $conv['id'],
        ], CategorieAvvisi::ASSISTENZA, 'high');
    }

    /**
     * Una risposta per chi ha chiesto aiuto: solo «hai una risposta», senza il testo.
     *
     * @param array<string, string|null> $conv
     */
    public function avvisaUtente(array $conv, string $link): int
    {
        $messaggio = ['titolo' => 'Assistenza MyDiBEST', 'corpo' => 'Hai una risposta dall\'assistenza. Tocca per leggerla.', 'url' => $link, 'tag' => 'assistenza-risposta'];
        if ($conv['utente_id'] !== null) { // a chi ha un account la risposta resta anche nell'elenco delle notifiche
            $messaggio = $this->nellElenco((int) $conv['utente_id'], CategorieAvvisi::ASSISTENZA, $messaggio);
        }

        return $this->manda($this->repo->perConversazione((int) $conv['id'], $conv['utente_id'] !== null ? (int) $conv['utente_id'] : null), $messaggio, CategorieAvvisi::ASSISTENZA);
    }

    /** Notifica di prova per l'operatore (pulsante «Prova»). Ritorna quante sono partite. */
    public function prova(int $utenteId, string $link): int
    {
        return $this->manda($this->repo->perUtente($utenteId, SottoscrizioniRepository::OPERATORE), [
            'titolo' => 'Notifiche attive', 'corpo' => 'Funziona: così vedrai le nuove richieste di assistenza.', 'url' => $link, 'tag' => 'assistenza-prova',
        ], CategorieAvvisi::PROVA);
    }
}
