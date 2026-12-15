<?php

declare(strict_types=1);

namespace App\Portale;

use App\Auth\Pubblico;

/**
 * I pulsanti «Cosa vuoi fare?» scelti dal pannello (admin/pulsanti_telefono.php): ordine, acceso o spento, nome, chi li vede, e i pulsanti aggiunti a mano.
 * Valgono per la Home dell'app Android e per quella del sito, da telefono e da computer (App\Portale\AzioniRapide li applica). Stanno in
 * configurazione_portale.pulsanti_telefono (JSON); vuoto = i pulsanti di partenza.
 *
 * Qui si decide solo che cosa si vede: un pulsante non dà mai un permesso, e quello di un servizio spento non compare comunque.
 */
final class PulsantiTelefono
{
    /** Chi può vedere un pulsante. «ospite» = non è entrato e non ha detto chi è. */
    public const GRUPPI = ['ospite' => 'Chi non ha detto chi è', 'studente' => 'Studenti', 'personale' => 'Docenti e personale', 'scuola' => 'Scuole', 'azienda' => 'Aziende ed enti'];

    /** I pulsanti del portale: nome, chi li vede di partenza (null = lo decide il servizio: solo chi può usarlo) e quando compaiono. */
    public const PORTALE = [
        'evento' => ['Prenota un evento', ['ospite', 'studente', 'personale', 'scuola', 'azienda'], 'Compare se c\'è almeno un\'area di eventi visibile.'],
        'scuola' => ['Formazione Scuola Lavoro', ['ospite', 'studente', 'personale', 'scuola'], 'Compare se l\'area Formazione Scuola Lavoro è visibile.'],
        'laboratorio' => ['Prenota un laboratorio', null, 'Compare a chi può prenotare almeno un laboratorio.'],
        'aula' => ["Prenota un'aula", null, 'Compare a chi può prenotare almeno un\'aula.'],
        'auto' => ["Prenota un'auto", null, 'Compare a chi può prenotare almeno un\'auto.'],
        'altro' => ['Sportelli e altre prenotazioni', null, 'Compare a chi può prenotare almeno una di queste risorse.'],
        'pubblicazione' => ['Richiedi una pubblicazione', null, 'Compare a chi può chiederla, se la procedura è aperta.'],
        'mie_pubblicazioni' => ['Le mie pubblicazioni', null, 'Compare a chi ne ha inviata una o può farlo.'],
        'pubblicazioni_approva' => ['Pubblicazioni da approvare', null, 'Compare a chi approva, con il numero di quelle che aspettano.'],
        'sos' => ['Aiuto in aula (SOS)', null, 'Compare a chi può chiedere aiuto, se SOS aule è aperto.'],
        'sos_interventi' => ['Richieste SOS', null, 'Compare a chi interviene in aula.'],
        'modulistica' => ['Modulistica e pratiche', ['ospite', 'studente'], 'Compare se c\'è almeno un modulo pubblicato nella modulistica della Didattica.'],
        'modulistica_amministrativa' => ['Modulistica amministrativa', ['personale'], 'Compare se c\'è almeno un modulo pubblicato nella modulistica dell\'Amministrazione.'],
        'convenzione' => ['Convenzione per una tesi', ['ospite', 'azienda'], ''],
        'assistenza' => ['Chiedi assistenza', ['ospite', 'studente', 'personale', 'scuola', 'azienda'], 'Compare se l\'assistenza è attiva.'],
    ];

    /** Le icone che l'app sa disegnare => [nome, icona del sito] */
    public const ICONE = [
        'evento' => ['Calendario', 'fa-calendar-day'], 'altro' => ['Calendario con spunta', 'fa-calendar-check'], 'modulistica' => ['Documento', 'fa-file-lines'],
        'scuola' => ['Scuola', 'fa-school'], 'convenzione' => ['Edificio', 'fa-building'], 'laboratorio' => ['Provetta', 'fa-flask'], 'aula' => ['Porta', 'fa-door-open'],
        'auto' => ['Auto', 'fa-car'], 'pubblicazione' => ['Megafono', 'fa-bullhorn'], 'sos' => ['Salvagente', 'fa-life-ring'], 'assistenza' => ['Fumetti', 'fa-comments'],
    ];

    /** Quanti pulsanti si possono aggiungere a mano. */
    public const MAX_AGGIUNTI = 12;

    private const MAX_TITOLO = 40;
    private const PREFISSO = 'mio_';

    public function __construct(private readonly ConfigurazioneRepository $configurazione)
    {
    }

    /** @return list<array{chiave: string, acceso: bool, titolo: string, chi: list<string>, link: string, icona: string}> tutti, nell'ordine scelto */
    public function elenco(): array
    {
        $salvati = json_decode((string) ($this->configurazione->riga()['pulsanti_telefono'] ?? ''), true);

        return self::normalizza(is_array($salvati) ? $salvati : []);
    }

    /** @param array<mixed> $voci */
    public function salva(array $voci): void
    {
        $this->configurazione->salvaPulsantiTelefono((string) json_encode(self::normalizza($voci), JSON_UNESCAPED_UNICODE));
    }

    /** Torna ai pulsanti di partenza (toglie anche quelli aggiunti). */
    public function ripristina(): void
    {
        $this->configurazione->salvaPulsantiTelefono('');
    }

    /** Un pulsante aggiunto a mano? */
    public static function aggiunto(string $chiave): bool
    {
        return str_starts_with($chiave, self::PREFISSO);
    }

    /** Perché un pulsante aggiunto non si può salvare; '' se va bene. */
    public static function errore(string $titolo, string $link): string
    {
        return match (true) {
            trim($titolo) === '' => 'Scrivi il nome del pulsante che hai aggiunto.',
            !self::linkValido(trim($link)) => 'L\'indirizzo del pulsante «' . trim($titolo) . '» non va bene: serve una pagina del portale (es. modulistica.php) oppure un indirizzo che comincia con https://.',
            default => '',
        };
    }

    /** Una pagina del portale («fsl.php?x=1#y») o un indirizzo https. */
    public static function linkValido(string $link): bool
    {
        return strlen($link) <= 500 && TestoSemplice::indirizzoSicuro($link) && !preg_match('/\s/', $link)
            && preg_match('~^(?:https://[a-z0-9][a-z0-9.-]*(?::\d+)?(?:[/?#].*)?|[a-z0-9_][a-z0-9_-]*(?:/[a-z0-9_-]+)*\.php(?:[?#].*)?)$~i', $link) === 1;
    }

    /**
     * I gruppi di GRUPPI in cui sta chi ha questi profili (nessun profilo = ospite).
     * «esterni» da solo non dice se è una scuola o un'azienda: vale per tutte e due; chi è l'una non vede la cosa dell'altra.
     *
     * @param list<string> $profili
     * @return list<string>
     */
    public static function gruppiDi(array $profili): array
    {
        if ($profili === []) {
            return ['ospite'];
        }
        $e = static fn (string ...$p): bool => (bool) array_intersect($p, $profili);

        return array_keys(array_filter([
            'studente' => $e(Pubblico::STUDENTI),
            'personale' => $e(Pubblico::DOCENTI, Pubblico::PTA, Pubblico::PERSONALE),
            'scuola' => $e(Pubblico::SCUOLE) || ($e(Pubblico::ESTERNI) && !$e(Pubblico::AZIENDE)),
            'azienda' => $e(Pubblico::AZIENDE) || ($e(Pubblico::ESTERNI) && !$e(Pubblico::SCUOLE)),
        ]));
    }

    /**
     * Solo chiavi, gruppi, icone e indirizzi ammessi. Un pulsante del portale nato dopo l'ultimo salvataggio va in fondo, acceso.
     *
     * @param array<mixed> $voci
     * @return list<array{chiave: string, acceso: bool, titolo: string, chi: list<string>, link: string, icona: string}>
     */
    public static function normalizza(array $voci): array
    {
        $out = [];
        $aggiunti = 0;
        foreach ($voci as $v) {
            if (!is_array($v) || !is_string($v['chiave'] ?? null)) {
                continue;
            }
            $chiave = $v['chiave'];
            $titolo = is_string($v['titolo'] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $v['titolo'])), 0, self::MAX_TITOLO) : '';
            $chi = array_values(array_intersect(array_keys(self::GRUPPI), is_array($v['chi'] ?? null) ? array_filter($v['chi'], 'is_string') : []));
            $link = $icona = '';
            if (isset(self::PORTALE[$chiave])) {
                $titolo = $titolo === self::PORTALE[$chiave][0] ? '' : $titolo; // '' = il nome di partenza
                $chi = self::PORTALE[$chiave][1] === null ? [] : $chi;
            } elseif (self::aggiunto($chiave)) {
                $link = is_string($v['link'] ?? null) ? trim($v['link']) : '';
                if ($aggiunti >= self::MAX_AGGIUNTI || self::errore($titolo, $link) !== '') {
                    continue;
                }
                $chiave = self::PREFISSO . ++$aggiunti;
                $icona = is_string($v['icona'] ?? null) && isset(self::ICONE[$v['icona']]) ? $v['icona'] : 'altro';
            } else {
                continue;
            }
            $out[$chiave] ??= ['chiave' => $chiave, 'acceso' => !empty($v['acceso']), 'titolo' => $titolo, 'chi' => $chi, 'link' => $link, 'icona' => $icona];
        }
        foreach (self::PORTALE as $chiave => [, $chi]) {
            $out[$chiave] ??= ['chiave' => $chiave, 'acceso' => true, 'titolo' => '', 'chi' => $chi ?? [], 'link' => '', 'icona' => ''];
        }

        return array_values($out);
    }
}
