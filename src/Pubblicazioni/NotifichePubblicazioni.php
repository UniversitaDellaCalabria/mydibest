<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Auth\UtenteRepository;
use App\Core\Sito;
use App\Email\InvioEmail;
use Throwable;

/**
 * Le email di una richiesta di pubblicazione. I testi stanno nel catalogo delle email (CatalogoPubblicazioni), modificabili dalla pagina «Email» del pannello.
 * I file NON si allegano: si scaricano dalla scheda (o, per chi approva, dalla pagina «Da approvare»).
 *
 * All'invio (richiestaInviata), secondo lo STATO con cui è nata la richiesta (ServizioPubblicazioni::statoIniziale):
 * - in uno dei due passaggi (l'approvazione è accesa E c'è un Direttore con un account): l'email del passaggio a chi può farlo (chiDeveFare) e la ricevuta a chi ha inviato, che dice
 *   «in attesa di approvazione» (solo se la ricevuta è accesa nelle impostazioni). NIENTE all'ufficio comunicazione: lo avvisa l'approvazione finale.
 *   · da_rivedere: «pubblicazioni_da_controllare» a chi controlla;
 *   · da_decidere: «pubblicazioni_da_decidere» al Direttore, con chi ha controllato.
 *   Nello stesso momento «pubblicazioni_conoscenza_invio» agli informati all'invio collegati a una voce della richiesta: la leggono dalla stessa pagina, senza decidere niente.
 * - altrimenti, come prima dell'approvazione: l'avviso alle persone della lista «Chi lavora» e, se accesa, la ricevuta a chi ha inviato. Con la lista vuota
 *   l'avviso non parte: resta nel log del server.
 *
 * Dopo una decisione (richiestaDecisa, chiamata DOPO che è salvata; chi riceve cosa lo dice destinatariDecisione):
 * - approvata in un passaggio che non è l'ultimo: l'email del passaggio dopo a chi lo fa (chi ha inviato non riceve niente: aspetta la fine) e «X ha già approvato»
 *   (pubblicazioni_decisa_altro) agli ALTRI dello stesso passaggio, quelli che avevano ricevuto la richiesta;
 * - approvata dal Direttore: l'avviso all'ufficio alle persone della lista «Chi lavora» (la richiesta è già nel file Excel), «la tua richiesta è stata approvata» a chi l'ha inviata,
 *   «X ha approvato» agli altri Direttori e l'email «per conoscenza», senza collegamenti, alla lista «Chi è informato»;
 * - respinta (in qualunque passaggio): «la tua richiesta è stata respinta», con il motivo, a chi l'ha inviata e «X ha respinto» agli altri dello stesso passaggio. A ufficio e conoscenza niente.
 *
 * Le email a chi ha inviato la richiesta dicono di scrivere, per le correzioni, a Costanti::EMAIL_PREDEFINITA (l'ufficio comunicazione).
 *
 * Se chi controlla ha corretto i testi (CorrezionePubblicazione), l'email «da decidere» al Direttore e quella «approvata» a chi ha inviato portano la frase « I testi sono stati rivisti da X.»
 * (segnaposto {{testi_rivisti_testo}}, vuoto se nessuno ha corretto niente) e l'avviso all'ufficio la aggiunge a quello che dice di chi ha fatto i passaggi. La frase viene dal registro (RegistroModifiche).
 *
 * Una persona riceve UNA sola email per evento (non si ripete né l'indirizzo né la persona dell'anagrafe, anche se è in più liste o è chi ha inviato la richiesta).
 * Un errore di invio non si propaga mai (la richiesta o la decisione sono già salvate): resta solo nel log del server.
 */
final class NotifichePubblicazioni
{
    /** Dove porta l'avviso a chi ha inviato: le sue richieste (nell'app è la schermata «Le mie richieste»). */
    private const LE_MIE = '/area_personale.php?vista=pubblicazioni';

    /**
     * Chi sta in più liste riceve l'email del primo di questi gruppi in cui compare: prima quella che chiede di lavorare (con il collegamento alla scheda o alla pagina di chi approva),
     * poi l'esito della propria richiesta, poi l'avviso agli altri dello stesso passaggio, per ultima la sola conoscenza.
     */
    private const PRECEDENZA_FINALE = ['ufficio', 'richiedente', 'altri', 'conoscenza'];
    private const PRECEDENZA_AVANTI = ['prossimo', 'altri'];
    private const PRECEDENZA_RESPINTA = ['richiedente', 'altri'];

    /** Il modello di email di chi deve fare un passaggio, per stato di attesa. */
    private const EMAIL_PASSAGGIO = [
        'da_rivedere' => 'pubblicazioni_da_controllare',
        'da_decidere' => 'pubblicazioni_da_decidere',
    ];

    public function __construct(
        private InvioEmail $invio,
        private ImpostazioniPubblicazioni $impostazioni,
        private PubblicazioniRepository $repo,
        private Sito $sito,
        private ConfigurazioneCampi $config,
        private PersonePubblicazioni $persone,
        private UtenteRepository $utenti,
        private ApprovazionePubblicazioni $approvazione,
        private RegistroModifiche $registro,
    ) {
    }

    /**
     * Le email dell'invio (vedi la descrizione della classe). Non lancia mai eccezioni.
     *
     * @param array<string, mixed> $utente la riga di utenti di chi ha inviato la richiesta
     */
    public function richiestaInviata(array $utente, int $id): void
    {
        try {
            $p = $this->repo->perId($id);
            if ($p === null) {
                return;
            }
            $riepilogo = RiepilogoRichiesta::tabella($p, $this->repo->allegati($id), $this->config);
            $quando = $this->quando((string) $p['inviata_il']);
            if (in_array((string) $p['stato'], Costanti::STATI_DI_ATTESA, true)) {
                $this->alPrimoPassaggio($p, $utente, $riepilogo, $quando, $id);

                return;
            }
            // senza approvazione l'avviso va alle persone della lista «Chi lavora», una volta sola per indirizzo
            $ufficio = array_column($this->persone->destinatari('ufficio'), 'email');
            $this->avviso(array_values(array_unique(array_map('strtolower', $ufficio))), $p, $utente, $riepilogo, $quando, $id);
            if ($this->impostazioni->ricevuta()) {
                $this->ricevuta($p, $utente, $riepilogo, $quando, 'pubblicazioni_docente_ricevuta', []);
            }
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] email non inviate: ' . $e->getMessage());
        }
    }

    /**
     * Le email dopo che una persona ha approvato o respinto un passaggio (vedi la descrizione della classe). Si chiama dopo che la decisione è salvata. Non lancia mai eccezioni.
     *
     * @param array<string, mixed> $decisore la riga di utenti di chi ha deciso
     * @param string $fase il passaggio che ha deciso (lo stato di partenza, quello mandato dal modulo)
     */
    public function richiestaDecisa(int $id, array $decisore, string $fase): void
    {
        try {
            $p = $this->repo->perId($id);
            if ($p === null || !isset(Costanti::PASSAGGI[$fase])) {
                return;
            }
            $dopo = (string) $p['stato'];
            if ($dopo === $fase) {
                return; // la decisione non c'è stata
            }
            $esito = $dopo === 'respinta' ? 'respinta' : ($dopo === 'ricevuta' ? 'finale' : 'avanti');
            $approvata = $esito !== 'respinta';
            $motivo = trim((string) ($p['respinta_motivo'] ?? ''));
            $nomeDecisore = trim((string) ($decisore['nome'] ?? '') . ' ' . (string) ($decisore['cognome'] ?? ''));
            $chi = $nomeDecisore !== '' ? $nomeDecisore : 'Un approvatore';
            // quando ha deciso: il rifiuto e l'approvazione finale stanno in decisa_il, gli altri passaggi nella loro colonna
            $colonnaIl = $esito === 'avanti' ? Costanti::PASSAGGI[$fase][3] : 'decisa_il';
            $quando = $this->quando((string) ($p[$colonnaIl] ?? ''));
            $titolo = (string) $p['titolo'];
            $autore = $this->autore($p);

            $liste = [
                'richiedente' => $esito === 'avanti' ? [] : $this->comeDestinatario($autore, $p),   // chi ha inviato lo sa alla fine, non a ogni passaggio
                'altri' => $this->chiDeveFare($fase),
            ];
            if ($esito === 'avanti') {
                $liste['prossimo'] = $this->chiDeveFare($dopo);
                if ($liste['prossimo'] === []) {
                    error_log('[Pubblicazioni] la richiesta n. ' . $id . ' è passata a «' . (Costanti::STATI[$dopo] ?? $dopo) . '» ma nessuno ha un indirizzo email valido: nessun avviso');
                }
            } elseif ($esito === 'finale') {
                $liste['ufficio'] = $this->persone->destinatari('ufficio');
                $liste['conoscenza'] = $this->persone->destinatari('conoscenza');
                if ($liste['ufficio'] === []) {
                    error_log('[Pubblicazioni] la richiesta n. ' . $id . ' è approvata ma nella lista «Chi lavora» nessuno ha un indirizzo email valido: nessun avviso all\'ufficio');
                }
            }
            $riepilogo = $approvata ? RiepilogoRichiesta::tabella($p, $this->repo->allegati($id), $this->config) : '';
            $passaggi = $approvata ? $this->passaggiTesto($p) : '';
            $rivisti = $approvata ? $this->testiRivisti($id) : '';

            $base = $this->sito->urlBase();
            foreach (self::destinatariDecisione($esito, $liste, (string) ($decisore['persona_id'] ?? '')) as $d) {
                [$chiave, $dati, $link] = match ($d['gruppo']) {
                    'prossimo' => [
                        self::EMAIL_PASSAGGIO[$dopo],
                        $this->datiPassaggio($p, $autore, $riepilogo, $this->quando((string) $p['inviata_il']), $passaggi) + ['nome' => $d['nome']],
                        $base . '/approva_pubblicazioni.php?id=' . $id,
                    ],
                    'ufficio' => [
                        'pubblicazioni_comunicazione_nuova',
                        $this->datiUfficio($p, $autore, $riepilogo, $this->quando((string) $p['inviata_il']), $chi, $quando, $passaggi . $rivisti),
                        $base . '/admin/pubblicazioni.php?id=' . $id,
                    ],
                    'richiedente' => [
                        $approvata ? 'pubblicazioni_approvata' : 'pubblicazioni_respinta',
                        ['nome' => $d['nome'], 'titolo' => $titolo, 'email_ufficio' => Costanti::EMAIL_PREDEFINITA]
                            + ($approvata ? ['approvata_da' => $chi, 'approvata_il' => $quando, 'testi_rivisti_testo' => $rivisti] : ['respinta_il' => $quando, 'motivo' => $motivo]),
                        $base . self::LE_MIE,
                    ],
                    'altri' => [
                        'pubblicazioni_decisa_altro',
                        ['nome' => $d['nome'], 'titolo' => $titolo, 'chi' => $chi, 'esito' => $approvata ? 'approvato' : 'respinto', 'quando' => $quando,
                            'motivo_testo' => !$approvata && $motivo !== '' ? ' Motivo: ' . $motivo : ''],
                        $base . '/approva_pubblicazioni.php?id=' . $id,
                    ],
                    'conoscenza' => [
                        'pubblicazioni_conoscenza',
                        // «inoltro_testo» non c'è più nel modello originale, ma un testo cambiato dal pannello può ancora averlo: si passa vuoto, altrimenti nell'email si leggerebbe {{inoltro_testo}}
                        ['nome' => $d['nome'], 'titolo' => $titolo, 'richiedente' => (string) $p['richiedente'], 'approvata_da' => $chi, 'approvata_il' => $quando, 'inoltro_testo' => '', 'riepilogo' => $riepilogo],
                        '',   // nessun collegamento: chi è solo informato non può aprire né il pannello né i file
                    ],
                };
                $this->manda($d['email'], $chiave, $dati, $link, 'email della decisione (' . $d['gruppo'] . ')');
            }
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] email della decisione non inviate: ' . $e->getMessage());
        }
    }

    /**
     * La regola di chi riceve un'email dopo la decisione di un passaggio, senza database. Ognuno compare una volta sola, nel primo gruppo della precedenza in cui sta: due voci sono la
     * stessa persona se hanno lo stesso indirizzo (maiuscole a parte) o la stessa persona dell'anagrafe. Una voce senza un indirizzo valido si salta. Chi ha deciso
     * non è tra gli «altri» da avvisare (nelle altre liste resta: se deve fare lui il passaggio dopo, lo riceve).
     *
     * @param string $esito «avanti» (approvato un passaggio che non è l'ultimo: contano «prossimo» e «altri»), «finale» (approvato dal Direttore: «ufficio», «richiedente», «altri», «conoscenza»)
     *                      o «respinta» (contano «richiedente» e «altri»)
     * @param array<string, list<array{email?: string, nome?: string, persona_id?: string}>> $liste gruppo (prossimo, ufficio, richiedente, altri, conoscenza) => voci; «altri» sono TUTTE le persone
     *                      dello stesso passaggio, compreso chi ha deciso (che si salta da solo)
     * @param string $personaDecisore la persona dell'anagrafe di chi ha deciso (vuota se il suo account non è collegato)
     * @return list<array{gruppo: string, email: string, nome: string}>
     */
    public static function destinatariDecisione(string $esito, array $liste, string $personaDecisore): array
    {
        $mio = trim($personaDecisore);
        $indirizziDecisore = [];
        foreach ($liste['altri'] ?? [] as $a) {
            if ($mio !== '' && ($a['persona_id'] ?? '') === $mio) {
                $indirizziDecisore[strtolower(trim((string) ($a['email'] ?? '')))] = true;   // chi ha deciso non riceve l'avviso, qualunque sia l'indirizzo
            }
        }
        $daSaltare = static fn (string $gruppo, string $email, string $persona): bool => $gruppo === 'altri'
            && (($mio !== '' && $persona === $mio) || isset($indirizziDecisore[strtolower($email)]));

        return self::unaVoltaSola($liste, match ($esito) {
            'finale' => self::PRECEDENZA_FINALE,
            'avanti' => self::PRECEDENZA_AVANTI,
            default => self::PRECEDENZA_RESPINTA,
        }, $daSaltare);
    }

    /**
     * Ognuno una volta sola, nel primo gruppo della precedenza in cui sta; le voci senza un indirizzo valido (o che $daSaltare scarta) non contano.
     *
     * @param array<string, list<array{email?: string, nome?: string, persona_id?: string}>> $liste
     * @param list<string> $precedenza
     * @param callable(string, string, string): bool $daSaltare gruppo, indirizzo, persona dell'anagrafe
     * @return list<array{gruppo: string, email: string, nome: string}>
     */
    private static function unaVoltaSola(array $liste, array $precedenza, callable $daSaltare): array
    {
        $serviti = [];
        $out = [];
        foreach ($precedenza as $gruppo) {
            foreach ($liste[$gruppo] ?? [] as $x) {
                $email = trim((string) ($x['email'] ?? ''));
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    continue;
                }
                $persona = trim((string) ($x['persona_id'] ?? ''));
                if ($daSaltare($gruppo, $email, $persona)) {
                    continue;
                }
                $chiavi = ['e:' . strtolower($email) => true] + ($persona !== '' ? ['p:' . $persona => true] : []);
                $doppione = array_intersect_key($chiavi, $serviti) !== [];
                $serviti += $chiavi;   // anche di un doppione: l'altro suo indirizzo è della stessa persona
                if (!$doppione) {
                    $out[] = ['gruppo' => $gruppo, 'email' => $email, 'nome' => (string) ($x['nome'] ?? '')];
                }
            }
        }

        return $out;
    }

    /**
     * Le persone che ricevono la richiesta in un passaggio (e quindi possono deciderla): chi controlla, i Direttori.
     * Con l'indirizzo letto adesso dall'anagrafe; chi non ha un indirizzo valido non c'è.
     *
     * @param string $fase lo stato di attesa del passaggio
     * @return list<array{persona_id: string, nominativo: string, nome: string, email: string, voci: list<string>}>
     */
    private function chiDeveFare(string $fase): array
    {
        return match ($fase) {
            'da_rivedere' => $this->persone->destinatari('revisore'),
            'da_decidere' => $this->persone->destinatari('direttore'),
            default => [],
        };
    }

    /**
     * Chi ha fatto i passaggi prima del Direttore, per chi deve decidere dopo e per l'ufficio: « L'ha controllata Y il ….», preceduto da « Il primo ok è di X il ….» per le richieste di quando c'era il primo approvatore (con lo spazio davanti; vuoto se
     * nessuno ha fatto il suo passaggio, per esempio perché non c'era nessuno).
     *
     * @param array<string, mixed> $p la riga di pubblicazioni
     */
    private function passaggiTesto(array $p): string
    {
        $testo = '';
        foreach ($this->approvazione->storia($p) as $s) {
            if ($s['esito'] !== 'fatto' || $s['passo'] === 'da_decidere') {
                continue;
            }
            $testo .= ($s['passo'] === Costanti::FASE_PRIMO_OK ? ' Il primo ok è di ' : ' L\'ha controllata ') . $s['chi'] . ' il ' . $this->quando($s['quando']) . '.';
        }

        return $testo;
    }

    /**
     * « I testi sono stati rivisti da X.» (con lo spazio davanti) se chi controlla ha cambiato qualcosa e il risultato non è tornato com'era; vuoto altrimenti. I nomi vengono dal registro.
     * Un errore nel leggerlo non ferma le email: la frase manca e basta.
     */
    private function testiRivisti(int $id): string
    {
        try {
            $r = RegistroModifiche::riassuntoCorrezioni($this->registro->correzioni($id));
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] correzioni non lette per l\'email: ' . $e->getMessage());

            return '';
        }
        if ($r['campi'] === []) {
            return '';
        }
        $chi = $r['chi'];
        $ultimo = array_pop($chi);

        return ' I testi sono stati rivisti da ' . ($chi === [] ? $ultimo : implode(', ', $chi) . ' e ' . $ultimo) . '.';
    }

    /**
     * La riga di utenti di chi ha inviato la richiesta. Un errore nel leggerla non ferma le altre email.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private function autore(array $p): array
    {
        try {
            return $this->utenti->perId((int) ($p['utente_id'] ?? 0)) ?? [];
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] chi ha inviato la richiesta non letto: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Chi ha inviato la richiesta come voce di destinatariDecisione.
     *
     * @param array<string, mixed> $autore
     * @param array<string, mixed> $p
     * @return list<array{email: string, nome: string, persona_id: string}>
     */
    private function comeDestinatario(array $autore, array $p): array
    {
        $email = trim((string) ($autore['email'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            error_log('[Pubblicazioni] esito non inviato a chi ha mandato la richiesta: non ha un indirizzo email valido nel portale');
        }
        $nome = trim((string) ($autore['nome'] ?? ''));

        return [['email' => $email, 'nome' => $nome !== '' ? $nome : (string) $p['richiedente'], 'persona_id' => (string) ($autore['persona_id'] ?? '')]];
    }

    /**
     * Approvazione in corso, all'invio: la richiesta va a chi può fare il primo passaggio non vuoto e, per conoscenza, agli informati all'invio delle sue voci; la ricevuta a chi ha
     * inviato dice che è in attesa. Chi ha inviato non riceve anche la copia per conoscenza della propria richiesta. Chi è anche tra chi decide
     * (per esempio chi approva e invia la propria richiesta) riceve l'email del passaggio, non la ricevuta: una sola email.
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $utente
     */
    private function alPrimoPassaggio(array $p, array $utente, string $riepilogo, string $quando, int $id): void
    {
        $stato = (string) $p['stato'];
        $dati = $this->datiPassaggio($p, $utente, $riepilogo, $quando, '');
        $link = $this->sito->urlBase() . '/approva_pubblicazioni.php?id=' . $id;
        $inviati = [];
        $persone = [];
        foreach ($this->chiDeveFare($stato) as $a) {
            $k = strtolower($a['email']);
            if (isset($inviati[$k])) {
                continue;
            }
            $inviati[$k] = true;
            $persone[$a['persona_id']] = true;
            $this->manda($a['email'], self::EMAIL_PASSAGGIO[$stato], ['nome' => $a['nome']] + $dati, $link, 'richiesta da fare');
        }
        if ($inviati === []) {
            error_log('[Pubblicazioni] la richiesta n. ' . $id . ' aspetta «' . (Costanti::STATI[$stato] ?? $stato) . '» ma nessuno ha un indirizzo email valido in anagrafe: nessun avviso partito');
        }
        $this->perConoscenzaAllInvio($p, $utente, $dati, $link, $inviati, $persone);
        if ($this->impostazioni->ricevuta()) {
            $this->ricevuta($p, $utente, $riepilogo, $quando, 'pubblicazioni_docente_attesa', $inviati);
        }
    }

    /**
     * L'email per conoscenza, all'invio, agli informati collegati a una voce della richiesta: non a chi la riceve già per deciderla né a chi l'ha inviata.
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $utente chi ha inviato la richiesta
     * @param array<string, string> $dati datiPassaggio
     * @param array<string, bool> $indirizzi indirizzi (minuscoli) già serviti
     * @param array<string, bool> $persone persone dell'anagrafe già servite
     */
    private function perConoscenzaAllInvio(array $p, array $utente, array $dati, string $link, array $indirizzi, array $persone): void
    {
        $indirizzi[strtolower(trim((string) ($utente['email'] ?? '')))] = true;
        $persone[(string) ($utente['persona_id'] ?? '')] = true;
        $passaA = (string) $p['stato'] === 'da_rivedere' ? 'a chi la controlla e poi al Direttore' : 'al Direttore';
        foreach (PersonePubblicazioni::collegati($this->persone->destinatari('approvatore'), $p) as $a) {
            $k = strtolower($a['email']);
            if (isset($indirizzi[$k]) || isset($persone[$a['persona_id']])) {
                continue;
            }
            $indirizzi[$k] = $persone[$a['persona_id']] = true;
            $this->manda($a['email'], 'pubblicazioni_conoscenza_invio', ['nome' => $a['nome'], 'passa_a' => $passaA] + $dati, $link, 'copia per conoscenza');
        }
    }

    /**
     * I dati dell'email a chi deve fare un passaggio (e a chi la riceve per conoscenza all'invio).
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $autore la riga di utenti di chi ha inviato la richiesta
     * @param string $passaggi chi ha già fatto i passaggi prima (passaggiTesto), con lo spazio davanti
     * @return array<string, string>
     */
    private function datiPassaggio(array $p, array $autore, string $riepilogo, string $inviataIl, string $passaggi): array
    {
        $email = trim((string) ($autore['email'] ?? ''));

        return [
            'titolo' => (string) $p['titolo'],
            'richiedente' => (string) $p['richiedente'],
            'email_testo' => $email !== '' ? ' (' . $email . ')' : '',
            'inviata_il' => $inviataIl,
            'passaggi_testo' => $passaggi,
            'testi_rivisti_testo' => $this->testiRivisti((int) $p['id']),
            'riepilogo' => $riepilogo,
        ];
    }

    /**
     * L'avviso all'ufficio comunicazione all'invio, quando non c'è l'approvazione.
     *
     * @param list<string> $indirizzi
     * @param array<string, mixed> $p
     * @param array<string, mixed> $utente
     */
    private function avviso(array $indirizzi, array $p, array $utente, string $riepilogo, string $quando, int $id): void
    {
        if ($indirizzi === []) {
            error_log('[Pubblicazioni] la richiesta n. ' . $id . ': avviso non inviato, nella lista «Chi lavora» nessuno ha un indirizzo email valido');

            return;
        }
        $dati = $this->datiUfficio($p, $utente, $riepilogo, $quando);
        $link = $this->sito->urlBase() . '/admin/pubblicazioni.php?id=' . $id;
        foreach ($indirizzi as $a) {
            $this->manda($a, 'pubblicazioni_comunicazione_nuova', $dati, $link, 'avviso a un indirizzo');
        }
    }

    /**
     * I dati dell'avviso all'ufficio comunicazione; chi ha approvato e quando restano vuoti se non c'è stata un'approvazione.
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $autore la riga di utenti di chi ha inviato la richiesta
     * @param string $passaggi chi ha fatto i passaggi prima del Direttore (passaggiTesto), con lo spazio davanti
     * @return array<string, string>
     */
    private function datiUfficio(array $p, array $autore, string $riepilogo, string $inviataIl, string $approvataDa = '', string $approvataIl = '', string $passaggi = ''): array
    {
        $email = trim((string) ($autore['email'] ?? ''));

        return [
            'titolo' => (string) $p['titolo'],
            'richiedente' => (string) $p['richiedente'],
            'email_testo' => $email !== '' ? ' (' . $email . ')' : '',
            'inviata_il' => $inviataIl,
            'approvata_da' => $approvataDa,
            'approvata_il' => $approvataIl,
            'approvazione_testo' => $approvataDa === '' ? '' : ' È stata approvata da ' . $approvataDa . ' il ' . $approvataIl . ' ed è già nel file Excel.' . $passaggi,
            'riepilogo' => $riepilogo,
        ];
    }

    /**
     * La ricevuta a chi ha inviato la richiesta.
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $utente
     * @param array<string, bool> $giaServiti indirizzi (minuscoli) che hanno già ricevuto un'email per questo evento: chi c'è non riceve anche la ricevuta
     */
    private function ricevuta(array $p, array $utente, string $riepilogo, string $quando, string $chiave, array $giaServiti): void
    {
        $a = trim((string) ($utente['email'] ?? ''));
        if ($a === '' || filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
            error_log('[Pubblicazioni] ricevuta non inviata: chi ha inviato la richiesta non ha un indirizzo email valido nel portale');

            return;
        }
        if (isset($giaServiti[strtolower($a)])) {
            return;
        }
        $dati = [
            'nome' => trim((string) ($utente['nome'] ?? '')) !== '' ? trim((string) $utente['nome']) : (string) $p['richiedente'],
            'titolo' => (string) $p['titolo'],
            'inviata_il' => $quando,
            'riepilogo' => $riepilogo,
            'email_ufficio' => Costanti::EMAIL_PREDEFINITA,
        ];
        $this->manda($a, $chiave, $dati, $this->sito->urlBase() . self::LE_MIE, 'ricevuta a chi ha inviato la richiesta');
    }

    /** Un'email: un errore (di invio o di eccezione) resta solo nel log. @param array<string, scalar|null> $dati */
    private function manda(string $a, string $chiave, array $dati, string $link, string $cosa): void
    {
        try {
            if (!$this->invio->invia($a, $chiave, $dati, $link)) {
                error_log('[Pubblicazioni] ' . $cosa . ' non inviata: ' . $this->invio->ultimoErrore());
            }
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] ' . $cosa . ' non inviata: ' . $e->getMessage());
        }
    }

    /** «19/11/2026 alle 10:00» da una data e ora salvate. */
    private function quando(string $inviataIl): string
    {
        $t = strtotime($inviataIl);

        return $t ? date('d/m/Y \a\l\l\e H:i', $t) : '';
    }
}
