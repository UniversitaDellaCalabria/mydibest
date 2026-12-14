<?php

declare(strict_types=1);

namespace App\Portale\MieiDati;

use App\Portale\AvvisiRicevuti;
use App\Assistenza\Costanti as Assistenza;
use App\Auth\UtenteRepository;
use App\Core\Orologio;
use App\Didattica\Costanti as Didattica;
use App\Pubblicazioni\Costanti as Pubblicazioni;
use App\SosAule\CampiSos;
use App\SosAule\Costanti as Sos;
use App\SosAule\ImpostazioniSos;
use App\Tutorato\Costanti as Tutorato;

/**
 * I dati che il portale ha su una persona, divisi per sezioni: è la sola fonte della pagina «I miei dati», del file JSON e del PDF, che quindi
 * dicono sempre la stessa cosa.
 *
 * Una sezione è: titolo, conservazione (in parole), pagina dove i dati si vedono già (se c'è) ed elementi; un elemento è una mappa
 * etichetta => valore, con valore testo oppure elenco (di testi o di mappe, per i messaggi). I valori vuoti non compaiono.
 * Non escono i dati di altre persone: niente nomi di operatori, partecipanti di gruppo, docenti o note interne.
 */
final class RaccoltaMieiDati
{
    private const MESI_ACCESSI = 12;
    private const FINO_A_RICHIESTA = 'Fino alla richiesta di cancellazione.';
    /** Campi del modulo di iscrizione che, in una prenotazione, possono contenere i nomi di altre persone (un numero invece resta). */
    private const CAMPI_DI_ALTRI = '/partecipant|accompagnat|componenti|student|alunn|membri|nominativ/i';
    private const ALTRE_PERSONE = '(non riportato: riguarda altre persone)';

    public function __construct(
        private readonly MieiDatiRepository $dati,
        private readonly Conservazione $conservazione,
        private readonly CampiSos $campiSos,
        private readonly ImpostazioniSos $impostazioniSos,
        private readonly Orologio $orologio,
    ) {
    }

    /**
     * @param array<string, mixed> $utente la riga di utenti
     * @return array<string, array{titolo: string, conservazione: string, link: string, link_testo: string, elementi: list<array<string, mixed>>}>
     */
    public function di(array $utente): array
    {
        $uid = (int) $utente['id'];
        $email = (string) UtenteRepository::emailVerificata($utente);
        $prenotazioni = $this->dati->prenotazioni($uid, $email);
        $c = $this->conservazione;
        $conservazionePrenotazioni = $c->mesiPrenotazioni > 0
            ? $c->mesiPrenotazioni . ' mesi dopo l\'attività nome e cognome vengono ridotti alle iniziali ed email, matricola, risposte al modulo, allegati e messaggi vengono cancellati.'
            : 'Per il tempo necessario alla gestione delle attività, al rilascio e alla verifica degli attestati e agli obblighi di documentazione dell\'Ateneo.';
        $giorniFoto = max(1, (int) $this->impostazioniSos->tutte()['conserva_foto_giorni']);

        return [
            'profilo' => self::sezione('Profilo', $c->mesiUtenti > 0 ? "Eliminato dopo {$c->mesiUtenti} mesi senza accessi." : 'Finché usi il servizio; su richiesta viene eliminato.',
                'profilo.php', 'Il mio profilo', [$this->profilo($utente, $email)]),
            'prenotazioni' => self::sezione('Prenotazioni', $conservazionePrenotazioni, 'miei_eventi.php', 'Eventi, attestati e sondaggi', $this->prenotazioni($prenotazioni)),
            'presenze' => self::sezione('Presenze e attestati', $conservazionePrenotazioni . ' I codici degli attestati restano verificabili.',
                'miei_eventi.php', 'Eventi, attestati e sondaggi', $this->presenze($prenotazioni)),
            'pratiche' => self::sezione('Pratiche della didattica', self::FINO_A_RICHIESTA, 'pratiche.php', 'Le mie pratiche', $this->pratiche($uid)),
            'moduli' => self::sezione('Risposte ai moduli (MyForms, esclusi quelli anonimi)', 'Dipende dal modulo: è scritta in ogni risposta.', 'forms.php', 'I moduli', $this->moduli($uid)),
            'pubblicazioni' => self::sezione('Richieste di pubblicazione', self::FINO_A_RICHIESTA, 'area_personale.php', 'Area personale', $this->pubblicazioni($uid)),
            'assistenza' => self::sezione('Conversazioni dell\'assistenza', $c->mesiAssistenza > 0
                    ? "{$c->mesiAssistenza} mesi dopo l'ultimo messaggio; poi i messaggi si cancellano e restano solo argomento, tempi e valutazione, senza dati identificativi."
                    : self::FINO_A_RICHIESTA, 'assistenza_storico.php', 'Le mie conversazioni', $this->assistenza($uid)),
            'sos' => self::sezione('Segnalazioni SOS aule', self::FINO_A_RICHIESTA . " Le foto allegate si cancellano $giorniFoto giorni dopo la chiusura.",
                'sos.php', 'SOS aule', $this->sos($uid)),
            'tutorato' => self::sezione('Incarichi di tutorato', $c->mesiIncarichi > 0
                    ? "{$c->mesiIncarichi} mesi dopo il protocollo restano solo nome, ore, compenso e numeri di protocollo; dati personali, PDF e registro vengono cancellati."
                    : 'Per il tempo necessario agli adempimenti amministrativi e contabili dell\'incarico; gli originali firmati sono conservati nel protocollo di Ateneo.',
                'il_mio_tutorato.php', 'Il mio tutorato', $this->tutorato(strtoupper(trim((string) ($utente['codice_fiscale'] ?? ''))), $email)),
            'notifiche' => self::sezione('Notifiche ricevute', AvvisiRicevuti::GIORNI . ' giorni, poi cancellate automaticamente.', '', '', array_map(
                static fn (array $a): array => self::pieni(['Quando' => self::quando($a['creato_il']), 'Titolo' => $a['titolo'], 'Testo' => $a['testo'], 'Letta il' => self::quando($a['letto_il'])]),
                $this->dati->avvisi($uid))),
            'accessi' => self::sezione('Accessi degli ultimi ' . self::MESI_ACCESSI . ' mesi', "{$c->mesiLog} mesi, poi cancellati automaticamente.", '', '', $this->accessi($uid)),
        ];
    }

    /**
     * @param list<array<string, mixed>> $elementi
     * @return array{titolo: string, conservazione: string, link: string, link_testo: string, elementi: list<array<string, mixed>>}
     */
    private static function sezione(string $titolo, string $conservazione, string $link, string $linkTesto, array $elementi): array
    {
        return ['titolo' => $titolo, 'conservazione' => $conservazione, 'link' => $link, 'link_testo' => $linkTesto, 'elementi' => $elementi];
    }

    /** @param array<string, mixed> $u @return array<string, mixed> */
    private function profilo(array $u, string $verificata): array
    {
        return self::pieni([
            'Nome' => $u['nome'] ?? '',
            'Cognome' => $u['cognome'] ?? '',
            'Email' => $u['email'] ?? '',
            'Email verificata' => trim((string) ($u['email'] ?? '')) === '' ? '' : ($verificata !== '' ? 'Sì' : 'No'),
            'Codice fiscale' => $u['codice_fiscale'] ?? '',
            'Matricola' => $u['matricola'] ?? '',
            'Matricola studente' => $u['matricola_studente'] ?? '',
            'Matricola dipendente' => $u['matricola_dipendente'] ?? '',
            'Codice meccanografico della scuola' => $u['scuola_codice'] ?? '',
            'Ultimo accesso' => self::quando($u['ultimo_accesso'] ?? null),
        ]);
    }

    /** @param list<array<string, mixed>> $prenotazioni @return list<array<string, mixed>> */
    private function prenotazioni(array $prenotazioni): array
    {
        $messaggi = self::perChiave($this->dati->messaggiPrenotazioni(self::ids($prenotazioni)), 'prenotazione_id');

        return array_map(static function (array $p) use ($messaggi): array {
            $risposte = [];
            foreach (json_decode((string) ($p['dati_custom_json'] ?? ''), true) ?: [] as $chiave => $valore) {
                $nome = str_replace('_', ' ', (string) $chiave);
                $testo = is_scalar($valore) ? (string) $valore : (string) json_encode($valore, JSON_UNESCAPED_UNICODE);
                if (str_contains($testo, 'uploads/')) {
                    $testo = 'File allegato';
                } elseif (!is_numeric($testo) && $testo !== '' && preg_match(self::CAMPI_DI_ALTRI, $nome) === 1) {
                    $testo = self::ALTRE_PERSONE;
                }
                $risposte[] = $nome . ': ' . $testo;
            }

            return self::pieni([
                'Attività' => $p['evento'] ?? '',
                'Turno' => $p['nome_turno'] ?? '',
                'Data' => self::giorno($p['data_turno'] ?? null),
                'Orario' => substr((string) ($p['orario_inizio'] ?? ''), 0, 5),
                'Luogo' => $p['luogo'] ?? '',
                'Codice' => $p['codice_prenotazione'],
                'Stato' => ucfirst(str_replace('_', ' ', (string) ($p['stato'] ?: 'confermata'))),
                'Prenotata il' => self::quando($p['data_prenotazione'] ?? null),
                'Posti' => (string) ($p['num_posti'] ?? 1),
                'Nome' => $p['nome'],
                'Cognome' => $p['cognome'],
                'Email' => $p['email'],
                'Matricola' => $p['matricola'],
                'Risposte al modulo' => $risposte,
                'Studenti nell\'elenco (nomi non riportati)' => (int) $p['n_studenti'] > 0 ? (string) $p['n_studenti'] : '',
                'Autorizzazione della scuola caricata' => $p['autorizzazione_nome'] ?? '',
                'Messaggi' => array_map(static fn (array $m): array => [
                    'quando' => self::quando($m['data_invio']),
                    'da' => $m['mittente_tipo'] === 'utente' ? 'Tu' : 'Segreteria',
                    'testo' => self::testo($m['messaggio']),
                ], $messaggi[(int) $p['id']] ?? []),
            ]);
        }, $prenotazioni);
    }

    /** @param list<array<string, mixed>> $prenotazioni @return list<array<string, mixed>> */
    private function presenze(array $prenotazioni): array
    {
        $con = array_values(array_filter($prenotazioni, static fn (array $p): bool => (int) ($p['presente'] ?? 0) === 1 || !empty($p['attestato_inviato'])));

        return array_map(static fn (array $p): array => self::pieni([
            'Attività' => $p['evento'] ?? '',
            'Data' => self::giorno($p['data_turno'] ?? null),
            'Codice' => $p['codice_prenotazione'],
            'Presente' => (int) ($p['presente'] ?? 0) === 1 ? 'Sì' : 'No',
            'Presenza registrata il' => self::quando($p['data_presenza'] ?? null),
            'Attestato inviato per email' => !empty($p['attestato_inviato']) ? 'Sì' : 'No',
        ]), $con);
    }

    /** @return list<array<string, mixed>> */
    private function pratiche(int $uid): array
    {
        $righe = $this->dati->pratiche($uid);
        $messaggi = self::perChiave($this->dati->messaggiPratiche(self::ids($righe)), 'pratica_id');

        return array_map(static fn (array $p): array => self::pieni([
            'Modulo' => $p['modulo'] ?? '',
            'Codice' => $p['codice'],
            'Stato' => Didattica::STATI_PRATICA[$p['stato']][0] ?? $p['stato'],
            'Creata il' => self::quando($p['creata_il']),
            'Aggiornata il' => self::quando($p['aggiornata_il']),
            'Nome' => $p['nome'],
            'Cognome' => $p['cognome'],
            'Email' => $p['email'],
            'Matricola' => $p['matricola'],
            'Risposte' => self::risposteModulo($p['risposte_json']),
            'Messaggi' => array_map(static fn (array $m): array => array_filter([
                'quando' => self::quando($m['creato_il']),
                'da' => $m['autore'] === 'studente' ? 'Tu' : 'Ufficio',
                'testo' => self::testo($m['testo']),
                'allegato' => (string) ($m['nome_allegato'] ?? ''),
            ], static fn (string $v): bool => $v !== ''), $messaggi[(int) $p['id']] ?? []),
        ]), $righe);
    }

    /** @return list<array<string, mixed>> */
    private function moduli(int $uid): array
    {
        return array_map(static fn (array $r): array => self::pieni([
            'Modulo' => $r['titolo'],
            'Inviata il' => self::quando($r['inviata_il']),
            'Modificata il' => self::quando($r['modificata_il']),
            'Ricevuta' => $r['codice_ricevuta'],
            'Email' => $r['email'],
            'Risposte' => self::risposteModulo($r['risposte_json']),
            'Conservazione' => (int) ($r['conserva_mesi'] ?? 0) > 0 ? (int) $r['conserva_mesi'] . ' mesi dall\'invio.' : self::FINO_A_RICHIESTA,
        ]), $this->dati->risposteMyForms($uid));
    }

    /** @return list<array<string, mixed>> */
    private function pubblicazioni(int $uid): array
    {
        $righe = $this->dati->pubblicazioni($uid);
        $allegati = self::perChiave($this->dati->allegatiPubblicazioni(self::ids($righe)), 'pubblicazione_id');
        $etichette = $righe === [] ? [] : $this->dati->etichetteCampiPubblicazioni();

        return array_map(static function (array $p) use ($allegati, $etichette): array {
            $destinatari = array_keys(array_filter(['cittadinanza' => $p['per_cittadinanza'], 'studenti' => $p['per_studenti'], 'docenti' => $p['per_docenti'], 'personale tecnico-amministrativo' => $p['per_pta']]));

            return self::pieni([
                'Titolo' => $p['titolo'],
                'Sottotitolo' => $p['sottotitolo'],
                'Stato' => Pubblicazioni::STATI[$p['stato']] ?? $p['stato'],
                'Inviata il' => self::quando($p['inviata_il']),
                'Modificata il' => self::quando($p['modificata_il']),
                'Richiedente' => $p['richiedente'],
                'Data dell\'evento' => self::giorno($p['data_evento']),
                'Pubblicare dal' => self::giorno($p['data_inizio_pubblicazione']),
                'Modalità' => $p['modalita'],
                'Destinatari' => implode(', ', $destinatari),
                'Contenuto' => self::testo($p['contenuto']),
                'Descrizione' => self::testo($p['descrizione']),
                'Sui social' => $p['social'] === null ? null : ((int) $p['social'] === 1 ? 'Sì' : 'No'),
                'Testo per i social' => $p['social_testo'],
                'Indirizzo indicato' => $p['url_docente'],
                'Altri collegamenti' => $p['altri_link_docente'],
                'Note' => $p['note'],
                'Etichette' => $p['tag'],
                'Altri campi' => self::campiAggiunti($p['campi_extra_json'], $etichette),
                'File allegati' => array_map(static fn (array $a): string => (string) $a['nome_originale'], $allegati[(int) $p['id']] ?? []),
                'Motivo del rifiuto' => $p['respinta_motivo'],
                'Pagina pubblicata' => $p['stato'] === 'pubblicata' ? $p['d_url_pubblicazione'] : '',
            ]);
        }, $righe);
    }

    /** @return list<array<string, mixed>> */
    private function assistenza(int $uid): array
    {
        $righe = $this->dati->conversazioni($uid);
        $messaggi = self::perChiave($this->dati->messaggiAssistenza(self::ids($righe)), 'conversazione_id');
        $chi = [Assistenza::DA_UTENTE => 'Tu', Assistenza::DA_BOT => 'Diby', Assistenza::DA_OPERATORE => 'Operatore'];

        return array_map(static fn (array $c): array => self::pieni([
            'Argomento' => Assistenza::nomeArgomento((string) $c['argomento']),
            'Stato' => Assistenza::STATI[$c['stato']] ?? $c['stato'],
            'Aperta il' => self::quando($c['creato_il']),
            'Chiusa il' => self::quando($c['chiusa_il']),
            'Collegata a' => $c['contesto_testo'],
            'Nome' => $c['nome'],
            'Email' => $c['email'],
            'Indirizzo IP' => $c['ip'],
            'La tua valutazione' => $c['valutazione'] === null ? '' : (string) $c['valutazione'],
            'Messaggi' => array_map(static fn (array $m): array => [
                'quando' => self::quando($m['creato_il']),
                'da' => $chi[$m['da']] ?? 'Operatore',
                'testo' => self::testo($m['testo']),
            ], $messaggi[(int) $c['id']] ?? []),
        ]), $righe);
    }

    /** @return list<array<string, mixed>> */
    private function sos(int $uid): array
    {
        $righe = $this->dati->segnalazioniSos($uid);
        if ($righe === []) {
            return [];
        }
        $note = self::perChiave($this->dati->noteSos($uid, self::ids($righe)), 'segnalazione_id');
        $etichette = array_column($this->campiSos->aggiunti(), 'etichetta', 'chiave');

        return array_map(static fn (array $s): array => self::pieni([
            'Codice' => $s['codice'],
            'Aula' => $s['aula'] ?? '',
            'Tipo di problema' => $s['tipo'] ?? '',
            'Urgenza' => $s['urgenza'],
            'Stato' => Sos::STATI[$s['stato']]['etichetta'] ?? $s['stato'],
            'Inviata il' => self::quando($s['inviata_il']),
            'Chiusa il' => self::quando($s['chiusa_il']),
            'Nome' => $s['nome'],
            'Cognome' => $s['cognome'],
            'Email' => $s['email'],
            'Telefono' => $s['telefono'],
            'Descrizione' => $s['descrizione'],
            'Altri campi' => self::campiAggiunti($s['campi_extra_json'], $etichette),
            'Foto allegata' => trim((string) ($s['foto'] ?? '')) !== '' ? 'Sì' : '',
            'Le tue note' => array_map(static fn (array $n): array => ['quando' => self::quando($n['quando']), 'testo' => (string) $n['nota']], $note[(int) $s['id']] ?? []),
        ]), $righe);
    }

    /** @return list<array<string, mixed>> */
    private function tutorato(string $codiceFiscale, string $email): array
    {
        $righe = $this->dati->incarichi($codiceFiscale, $email);
        $ids = self::ids($righe);
        $registro = self::perChiave($this->dati->registroTutorato($ids), 'incarico_id');
        $dichiarazioni = self::perChiave($this->dati->dichiarazioniTutorato($ids), 'incarico_id');

        return array_map(static fn (array $i): array => self::pieni([
            'Bando' => trim($i['bando'] . ' ' . $i['anno_accademico']),
            'Codice' => $i['codice'],
            'Stato' => Tutorato::STATI_INCARICO[$i['stato']][0] ?? $i['stato'],
            'Creato il' => self::quando($i['creata_il']),
            'Nome' => $i['nome'],
            'Cognome' => $i['cognome'],
            'Luogo di nascita' => $i['luogo_nascita'],
            'Data di nascita' => self::giorno($i['data_nascita']),
            'Residenza' => trim($i['indirizzo'] . ' ' . $i['civico'] . ', ' . $i['comune_residenza'], ' ,'),
            'Codice fiscale' => $i['codice_fiscale'],
            'Email' => $i['email'],
            'Telefono' => $i['telefono'],
            'Attività' => self::testo($i['attivita']),
            'Ore' => $i['ore'],
            'Periodo' => $i['periodo'],
            'Compenso (euro)' => $i['compenso'],
            'Protocollo' => $i['protocollo'] === '' ? '' : trim($i['protocollo'] . ' del ' . self::giorno($i['protocollo_data'])),
            'Dichiarazione per il pagamento' => isset($dichiarazioni[(int) $i['id']]) ? 'Compilata (i dati bancari sono cifrati e non sono riportati qui)' : '',
            'Registro delle attività' => array_map(static fn (array $r): array => [
                'data' => self::giorno($r['data']), 'ore' => (string) $r['ore'], 'attivita' => self::testo($r['attivita']), 'stato' => Tutorato::STATI_REGISTRO[$r['stato']][0] ?? (string) $r['stato'],
            ], $registro[(int) $i['id']] ?? []),
        ]), $righe);
    }

    /** @return list<array<string, mixed>> */
    private function accessi(int $uid): array
    {
        $dal = $this->orologio->adesso()->modify('-' . self::MESI_ACCESSI . ' months')->format('Y-m-d H:i:s');

        return array_map(static fn (array $a): array => self::pieni([
            'Quando' => self::quando($a['created_at']),
            'Tipo' => $a['tipo'],
            'Indirizzo IP' => $a['ip'],
            'Browser' => $a['user_agent'],
        ]), $this->dati->accessi($uid, $dal));
    }

    // ───────────────────────────── Aiuti ─────────────────────────────

    /**
     * Le risposte di un modulo online (formato di App\Didattica\LetturaRisposte): «domanda: risposta», senza percorsi dei file e metadati.
     *
     * @return list<string>
     */
    private static function risposteModulo(mixed $json): array
    {
        $out = [];
        foreach (json_decode((string) $json, true) ?: [] as $r) {
            if (!is_array($r) || !empty($r['nascosto'])) {
                continue;
            }
            $valore = (string) ($r['valore'] ?? '');
            if (!empty($r['file'])) {
                $valore = trim('File allegato: ' . ($r['nome_file'] ?? ''), ' :');
            } elseif (!empty($r['righe']) && is_array($r['righe'])) {
                $colonne = array_map(static fn (mixed $c): string => is_array($c) ? (string) ($c['nome'] ?? $c['etichetta'] ?? '') : (string) $c, array_values((array) ($r['colonne'] ?? [])));
                $righe = array_map(static fn (mixed $riga): string => implode(' | ', array_filter(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', (array) $riga), static fn (string $v): bool => $v !== '')), $r['righe']);
                $valore = trim(implode(' | ', array_filter($colonne)) . "\n" . implode("\n", $righe));
            }
            $out[] = (string) ($r['etichetta'] ?? 'Domanda') . ': ' . $valore;
        }

        return $out;
    }

    /** @param array<string, string> $etichette @return list<string> */
    private static function campiAggiunti(mixed $json, array $etichette): array
    {
        $out = [];
        foreach (json_decode((string) $json, true) ?: [] as $chiave => $valore) {
            if (is_scalar($valore) && trim((string) $valore) !== '') {
                $out[] = (($etichette[$chiave] ?? '') ?: 'Campo non più in uso') . ': ' . $valore;
            }
        }

        return $out;
    }

    /** Senza le voci vuote. @param array<string, mixed> $voci @return array<string, mixed> */
    private static function pieni(array $voci): array
    {
        return array_filter(array_map(static fn (mixed $v): mixed => is_array($v) ? $v : (string) ($v ?? ''), $voci), static fn (mixed $v): bool => $v !== '' && $v !== []);
    }

    /** I testi salvati come HTML (messaggi, descrizioni) tornano testo. */
    private static function testo(mixed $html): string
    {
        $t = preg_replace('~<br\s*/?>|</p>~i', "\n", (string) $html);

        return trim(html_entity_decode(strip_tags((string) $t), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function quando(mixed $data): string
    {
        $t = strtotime((string) $data);

        return $t === false ? '' : date('d/m/Y H:i', $t);
    }

    private static function giorno(mixed $data): string
    {
        $t = strtotime((string) $data);

        return $t === false ? '' : date('d/m/Y', $t);
    }

    /** @param list<array<string, mixed>> $righe @return list<int> */
    private static function ids(array $righe): array
    {
        return array_map(static fn (array $r): int => (int) $r['id'], $righe);
    }

    /** @param list<array<string, mixed>> $righe @return array<int, list<array<string, mixed>>> */
    private static function perChiave(array $righe, string $chiave): array
    {
        $out = [];
        foreach ($righe as $r) {
            $out[(int) $r[$chiave]][] = $r;
        }

        return $out;
    }

    /** Un valore di un elemento scritto in righe di testo (per la pagina e per il PDF). */
    public static function inParole(mixed $valore): string
    {
        if (!is_array($valore)) {
            return (string) $valore;
        }

        return implode("\n", array_map(static fn (mixed $v): string => is_array($v) ? implode(' · ', $v) : (string) $v, $valore));
    }
}
