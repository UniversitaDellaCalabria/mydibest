<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Core\Database;
use App\Core\Esito;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Infrastructure\Audit\AuditLog;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * Le correzioni ai testi di una richiesta da parte di chi la controlla (secondo passaggio dell'approvazione, stato «da_rivedere»).
 *
 * - Chi: SOLO chi sta in «Chi controlla e corregge» (account collegato, persona_id) e SOLO con la richiesta «da_rivedere». Il controllo sta qui, non nella pagina: un invio manomesso non corregge.
 * - Cosa: i campi scritti dal docente (CAMPI) e i campi nuovi dell'amministratore (x_<n>), quelli che il modulo oggi chiede (visibili). NIENTE file: locandina, copertina per i social, altri allegati
 *   e immagini si guardano e basta. Un campo nascosto dalla configurazione non si mostra e il suo valore salvato non si tocca mai (normalizza() lo svuoterebbe: qui si scrivono solo i campi cambiati).
 * - Come si controlla: con le regole del form (RegolePubblicazione::valida, CampiAggiunti::leggi), senza chiedere i file. Contano solo gli errori dei campi CAMBIATI: un campo lasciato com'era non
 *   blocca mai il salvataggio, anche se oggi non passerebbe (data di inizio ormai passata, limite abbassato dopo l'invio, pagina tolta dall'elenco, campo reso obbligatorio dopo).
 * - Due persone insieme: la pagina manda «versione», un'impronta dei valori che la persona ha visto. La riga si legge bloccata (FOR UPDATE) e se l'impronta non è più quella nessuno ha scritto
 *   niente: la seconda persona legge chi ha corretto e quando, e riceve indietro quello che aveva scritto (lo ridisegna la pagina).
 * - «Salva e approva» è UNA transazione: la correzione e l'approvazione del controllo insieme, o niente (se l'approvazione non riesce, anche la correzione e la riga del registro tornano indietro).
 *   Le email partono dopo, quando la pagina ha il risultato.
 * - Il registro: una riga «testi corretti» con, campo per campo, il valore di prima e quello di adesso (RegistroModifiche li rilegge); se non è cambiato niente non si scrive niente.
 * - Il contenuto è HTML: passa sempre da RegolePubblicazione::normalizza (Testi::pulisciHtmlSemplice), prima di essere confrontato e scritto.
 */
final class CorrezionePubblicazione
{
    /** I campi del form del docente che chi controlla può correggere (le chiavi di ConfigurazioneCampi): «destinatari» sono le quattro caselle per_*. */
    public const CAMPI = [
        'data_evento', 'modalita', 'url_docente', 'altri_link_docente', 'titolo', 'sottotitolo', 'contenuto', 'destinatari', 'social_testo', 'tag', 'data_inizio_pubblicazione', 'note',
    ];

    /** Il passaggio in cui si corregge: lo stato che la persona ha visto. */
    public const FASE = 'da_rivedere';

    public function __construct(
        private Database $db,
        private PersonePubblicazioni $persone,
        private ConfigurazioneCampi $config,
        private CampiAggiunti $aggiunti,
        private ImpostazioniPubblicazioni $impostazioni,
        private PubblicazioniRepository $repo,
        private ApprovazionePubblicazioni $approvazione,
        private AuditLog $audit,
        private IndirizzoClient $client,
        private Orologio $orologio,
        private RegistroModifiche $registro,
    ) {
    }

    /**
     * Se l'utente può correggere QUESTA richiesta adesso: è tra chi controlla, la richiesta è del form e sta aspettando il controllo.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @param array<string, mixed> $p la riga di pubblicazioni
     */
    public function puoCorreggere(?array $utente, array $p): bool
    {
        return (string) ($p['stato'] ?? '') === self::FASE && ($p['origine'] ?? 'form') === 'form' && $this->persone->eRevisore($utente);
    }

    /**
     * I campi che la pagina mostra a chi corregge, nell'ordine del modulo: quelli di CAMPI e i campi nuovi, solo i VISIBILI (un campo nascosto non c'è e non si tocca).
     *
     * @return list<array<string, mixed>> le voci di ConfigurazioneCampi::campi()
     */
    public function campi(): array
    {
        return array_values(array_filter(
            $this->config->campi(),
            static fn (array $c): bool => $c['visibile'] && (in_array($c['chiave'], self::CAMPI, true) || !empty($c['extra']))
        ));
    }

    /**
     * I valori salvati dei campi che si possono correggere, con i nomi delle caselle del modulo (per_* una per una, il resto con la chiave del campo): quello che il modulo mostra all'apertura.
     *
     * @param array<string, mixed> $p la riga di pubblicazioni
     * @return array<string, string>
     */
    public function valoriSalvati(array $p): array
    {
        $out = [];
        foreach ($this->campi() as $c) {
            if ($c['chiave'] === 'destinatari') {
                foreach (array_keys(Costanti::DESTINATARI) as $d) {
                    $out[$d] = (int) ($p[$d] ?? 0) === 1 ? '1' : '';
                }
            } else {
                $out[$c['chiave']] = trim((string) ($p[$c['chiave']] ?? ''));
            }
        }

        return $out;
    }

    /** L'impronta di quello che la persona vede aprendo il modulo: se cambia prima del salvataggio, qualcun altro ha corretto. @param array<string, mixed> $p */
    public function versione(array $p): string
    {
        return substr(sha1((string) json_encode($this->valoriSalvati($p), JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * Cosa cambierebbe salvando quello che arriva dal modulo, senza scrivere niente.
     *
     * @param array<string, mixed> $p la riga di pubblicazioni (com'è adesso)
     * @param array<string, mixed> $post quello che arriva dal modulo
     * @return array{errori: array<string, string>, campi: array<string, string|int|null>, extra: array<string, string>, cambi: array<string, array{da: string, a: string}>}
     *   campi/extra = SOLO i valori cambiati, da scrivere; cambi = campo per campo il valore di prima e di adesso (i testi di «destinatari» sono in parole)
     */
    public function esamina(array $p, array $post): array
    {
        $campi = $this->campi();
        $pagine = $this->impostazioni->pagine();
        $nascosti = $this->config->nascosti();
        $visibili = array_column($campi, 'chiave');

        // i dati per le regole: la riga com'è, con sopra i valori dei campi che il modulo mostra
        $dati = $p;
        foreach ($campi as $c) {
            $k = $c['chiave'];
            if (!empty($c['extra']) || $k === 'url_docente') {
                continue;
            }
            if ($k === 'destinatari') {
                foreach (array_keys(Costanti::DESTINATARI) as $d) {
                    $dati[$d] = empty($post[$d]) ? 0 : 1;
                }
            } else {
                $dati[$k] = is_scalar($post[$k] ?? '') ? (string) $post[$k] : '';
            }
        }
        if (in_array('url_docente', $visibili, true)) {
            // «Altra pagina» può portare più indirizzi (la pagina li mostra separati da uno spazio, come li ha salvati chi ha inviato): ognuno è una scelta a sé
            $scelte = is_array($post['pagine_scelte'] ?? null) ? array_values(array_filter($post['pagine_scelte'], 'is_string')) : [];
            $altre = is_scalar($post['altra_pagina'] ?? '') ? self::indirizzi((string) ($post['altra_pagina'] ?? '')) : [];
            $dati['url_docente'] = RegolePubblicazione::conPagine([
                'url_docente' => is_scalar($post['url_docente'] ?? '') ? (string) ($post['url_docente'] ?? '') : '',
                'pagine_scelte' => [...$scelte, ...$altre],
                'altra_pagina' => '',
            ], $pagine)['url_docente'];
        }
        $dati['social'] = '1';

        $nuovo = RegolePubblicazione::normalizza($dati, $nascosti);
        $prima = RegolePubblicazione::normalizza($p + ['social' => '1'], $nascosti);
        $cambi = [];
        $scrivi = [];
        foreach ($campi as $c) {
            $k = $c['chiave'];
            if (!empty($c['extra'])) {
                continue;
            }
            if ($k === 'destinatari') {
                $da = array_keys(array_filter(array_intersect_key($prima, Costanti::DESTINATARI)));
                $a = array_keys(array_filter(array_intersect_key($nuovo, Costanti::DESTINATARI)));
                if ($da !== $a) {
                    $cambi[$k] = ['da' => self::nomiVoci($da), 'a' => self::nomiVoci($a)];
                    $scrivi += array_intersect_key($nuovo, Costanti::DESTINATARI);
                }
            } elseif ($k === 'url_docente') {
                // le stesse pagine in un altro ordine non sono un cambiamento
                $da = self::indirizzi((string) ($prima[$k] ?? ''));
                $a = self::indirizzi((string) ($nuovo[$k] ?? ''));
                $uguali = array_diff($da, $a) === [] && array_diff($a, $da) === [];
                if (!$uguali) {
                    $cambi[$k] = ['da' => implode("\n", $da), 'a' => implode("\n", $a)];
                    $scrivi[$k] = $nuovo[$k];
                }
            } else {
                $da = (string) ($prima[$k] ?? '');
                $a = (string) ($nuovo[$k] ?? '');
                // l'editor del contenuto rimanda un a capo tra un paragrafo e l'altro anche se nessuno ha toccato niente: tra due tag non è una correzione
                $uguali = $k === 'contenuto' ? self::senzaAcapoTraTag($da) === self::senzaAcapoTraTag($a) : $da === $a;
                if (!$uguali) {
                    $cambi[$k] = ['da' => $da, 'a' => $a];
                    $scrivi[$k] = $nuovo[$k];
                }
            }
        }

        // campi nuovi a scelta (radio, caselle multiple): una scelta fatta da chi ha inviato e poi tolta dall'elenco resta com'è se resta spuntata. La sua scelta non si legge
        // con le regole di oggi (la rifiuterebbero): si tiene da parte, si legge il resto e poi si rimette insieme.
        $tenute = [];
        $postLetto = $post;
        foreach ($campi as $c) {
            if (empty($c['extra']) || !in_array($c['tipo'], ['radio', 'multicheck'], true)) {
                continue;
            }
            $k = $c['chiave'];
            $vecchie = array_values(array_diff(self::scelte((string) ($p[$k] ?? '')), array_map('strval', (array) ($c['opzioni'] ?? []))));
            if ($vecchie === []) {
                continue;
            }
            $postate = $c['tipo'] === 'radio'
                ? self::scelte(is_scalar($post[$k] ?? '') ? (string) ($post[$k] ?? '') : '')
                : array_values(array_filter((array) ($post[$k] ?? []), 'is_string'));
            $restano = array_values(array_intersect($postate, $vecchie));
            if ($restano !== []) {
                $tenute[$k] = $restano;
                $postLetto[$k] = $c['tipo'] === 'radio' ? '' : array_values(array_diff($postate, $restano));
            }
        }

        // i campi nuovi: i valori si leggono con lo stesso codice di MyForms
        $letti = $this->aggiunti->leggi($postLetto);
        foreach ($tenute as $k => $restano) {
            if ($postLetto[$k] === '' || $postLetto[$k] === []) {
                unset($letti['errori'][$k]);   // ha già una scelta (quella di prima): «obbligatorio» è soddisfatto
            }
            $letti['valori'][$k] = implode(', ', [...self::scelte((string) ($letti['valori'][$k] ?? '')), ...$restano]);
        }
        $extra = [];
        foreach ($campi as $c) {
            if (empty($c['extra'])) {
                continue;
            }
            $k = $c['chiave'];
            $da = trim((string) ($p[$k] ?? ''));
            $a = trim((string) ($letti['valori'][$k] ?? ''));
            $stesseScelte = $c['tipo'] === 'multicheck' && self::scelte($da) === array_values(array_intersect(self::scelte($da), self::scelte($a)))
                && count(self::scelte($da)) === count(self::scelte($a));   // le stesse caselle in un altro ordine non sono una correzione
            if ($da !== $a && !$stesseScelte) {
                $cambi[$k] = ['da' => ConfigurazioneCampi::valoreInParole((string) $c['tipo'], $da), 'a' => ConfigurazioneCampi::valoreInParole((string) $c['tipo'], $a)];
                $extra[$k] = $a;
            }
        }

        // gli errori: quelli delle regole del form, ma solo dei campi cambiati (i file non si chiedono mai)
        $errori = RegolePubblicazione::valida($dati, [], $this->oggi(), false, $this->impostazioni->limiti(), $this->config->regole(), $pagine) + $letti['errori'];

        return ['errori' => array_intersect_key($errori, $cambi), 'campi' => $scrivi, 'extra' => $extra, 'cambi' => $cambi];
    }

    /**
     * Salva le correzioni e, se $approva, approva il controllo nella stessa transazione.
     *
     * @param array<string, mixed> $utente la riga di utenti di chi corregge
     * @param array<string, mixed> $post quello che arriva dal modulo: i campi, «fase» (lo stato che la persona ha visto) e «versione» (l'impronta di quello che ha visto)
     * @return array{riuscito: bool, messaggio: string, errori: array<string, string>, conflitto: bool, cambiati: int}
     *   riuscito false con errori = campi da correggere (la pagina si ridisegna con quanto scritto); conflitto = un'altra persona ha corretto nel frattempo; cambiati = i campi scritti
     */
    public function salva(int $id, array $utente, array $post, bool $approva): array
    {
        try {
            return $this->db->transazione(function () use ($id, $utente, $post, $approva): array {
                $p = $this->repo->perIdPerModifica($id);
                if ($p === null) {
                    return self::no('La richiesta non esiste più.');
                }
                if ((string) ($post['fase'] ?? '') !== self::FASE) {
                    return self::no('Non so quale passaggio stai correggendo: riapri la richiesta e riprova.');
                }
                if ((string) $p['stato'] !== self::FASE) {
                    return self::no($this->approvazione->giaDecisa($id, self::FASE));
                }
                if (!$this->puoCorreggere($utente, $p)) {
                    return self::no('Non sei tra le persone che controllano e correggono le richieste di pubblicazione.');
                }
                if ((string) ($post['versione'] ?? '') !== $this->versione($p)) {
                    return ['conflitto' => true] + self::no($this->messaggioConflitto($id));
                }
                $e = $this->esamina($p, $post);
                if ($e['errori'] !== []) {
                    return ['errori' => $e['errori']] + self::no('Ci sono dei campi da sistemare: non è stato salvato niente. Quello che hai scritto è ancora qui sotto.');
                }
                $cambiati = count($e['cambi']);
                if ($cambiati > 0) {
                    if ($this->repo->correggi($id, $e['campi'], $e['extra']) <= 0) {
                        throw new RuntimeException('correzione non scritta');
                    }
                    // la riga del registro è l'unico posto in cui resta il testo di prima (lo legge il Direttore): una correzione senza traccia non deve esistere
                    $traccia = $this->audit->registra(
                        (int) $utente['id'],
                        'Richieste di pubblicazione: ' . RegistroModifiche::TIPO_CORREZIONE,
                        ['id' => $id, 'titolo' => (string) ($e['campi']['titolo'] ?? $p['titolo']), 'cambi' => $e['cambi']],
                        $this->client->ip() ?? 'Sconosciuto'
                    );
                    if (!$traccia) {
                        throw new RuntimeException('riga del registro non scritta');
                    }
                }
                if ($approva) {
                    // l'approvazione del controllo è nella stessa transazione: se non riesce, tutto torna com'era (anche la correzione e la sua riga nel registro)
                    $esito = $this->approvazione->approva($id, $utente, self::FASE);
                    if (!$esito->riuscito) {
                        throw new DomainException($esito->messaggio);
                    }

                    return ['riuscito' => true, 'messaggio' => ($cambiati > 0 ? 'Correzioni salvate. ' : '') . $esito->messaggio, 'errori' => [], 'conflitto' => false, 'cambiati' => $cambiati];
                }

                return ['riuscito' => true, 'messaggio' => $cambiati > 0 ? ($cambiati === 1 ? 'Correzione salvata.' : 'Correzioni salvate.') : 'Non hai cambiato niente: non c\'era niente da salvare.', 'errori' => [], 'conflitto' => false, 'cambiati' => $cambiati];
            });
        } catch (DomainException $x) {
            return self::no($x->getMessage());   // l'approvazione ha detto di no: la transazione è tornata indietro
        } catch (Throwable $x) {
            error_log('[Pubblicazioni] correzione non salvata: ' . $x->getMessage());

            return self::no('Non è stato possibile salvare le correzioni: riprova tra qualche minuto.');
        }
    }

    /**
     * Approva il controllo senza cambiare niente (l'app: le correzioni si scrivono nella pagina del portale), con la garanzia di «Salva e approva»:
     * se un altro ha corretto i testi dopo che la persona li ha letti, non si approva quello che non ha visto.
     *
     * @param array<string, mixed> $utente la riga di utenti di chi approva
     * @param string $versione l'impronta di quello che la persona ha letto (versione())
     */
    public function approvaVisto(int $id, array $utente, string $versione): Esito
    {
        try {
            return $this->db->transazione(function () use ($id, $utente, $versione): Esito {
                $p = $this->repo->perIdPerModifica($id);
                if ($p !== null && $this->puoCorreggere($utente, $p) && $versione !== $this->versione($p)) {
                    return Esito::errore('I testi di questa richiesta sono stati corretti dopo che li hai letti: non è stato approvato niente. Rileggi e riprova.');
                }

                // tutto il resto (la richiesta che non c'è più, il passaggio cambiato, chi può) lo controlla l'approvazione
                return $this->approvazione->approva($id, $utente, self::FASE);
            });
        } catch (Throwable $x) {
            error_log('[Pubblicazioni] controllo non approvato: ' . $x->getMessage());

            return Esito::errore('Non è stato possibile salvare la decisione: riprova tra qualche minuto.');
        }
    }

    /** Chi ha corretto per ultimo e quando, per dirlo a chi ha perso il confronto. */
    private function messaggioConflitto(int $id): string
    {
        $correzioni = $this->registro->correzioni($id);
        $ultima = $correzioni === [] ? null : $correzioni[array_key_last($correzioni)];
        $chi = $ultima !== null ? $ultima['chi'] . ' ha corretto questa richiesta il ' . date('d/m/Y \a\l\l\e H:i', (int) strtotime($ultima['quando'])) : 'Un\'altra persona ha corretto questa richiesta';

        return $chi . ' mentre scrivevi: non è stato salvato niente. Quello che avevi scritto è ancora qui sotto: controlla i campi segnati e premi di nuovo il pulsante per salvare le tue correzioni al posto di quelle.';
    }

    /** @return array{riuscito: bool, messaggio: string, errori: array<string, string>, conflitto: bool, cambiati: int} */
    private static function no(string $messaggio): array
    {
        return ['riuscito' => false, 'messaggio' => $messaggio, 'errori' => [], 'conflitto' => false, 'cambiati' => 0];
    }

    /** Il contenuto HTML senza gli spazi e gli a capo tra un tag e il successivo: serve solo a confrontare, non a salvare. */
    private static function senzaAcapoTraTag(string $html): string
    {
        return (string) preg_replace('/>\s+</u', '><', trim($html));
    }

    /** Le scelte di un campo a scelta come sono salvate (separate da virgola), senza vuoti. @return list<string> */
    private static function scelte(string $testo): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $testo)), static fn (string $s): bool => $s !== ''));
    }

    /** Gli indirizzi di un campo «uno per riga», senza doppioni. @return list<string> */
    private static function indirizzi(string $testo): array
    {
        return array_values(array_unique(preg_split('/\s+/u', trim($testo), -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /** @param list<string> $chiavi chiavi di Costanti::DESTINATARI @return string «Cittadinanza, Docenti» (o «nessuno») */
    private static function nomiVoci(array $chiavi): string
    {
        $nomi = PersonePubblicazioni::nomiVoci($chiavi);

        return $nomi === [] ? '' : implode(', ', $nomi);
    }

    private function oggi(): string
    {
        return $this->orologio->adesso()->format('Y-m-d');
    }
}
