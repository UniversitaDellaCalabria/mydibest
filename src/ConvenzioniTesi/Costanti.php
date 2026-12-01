<?php

declare(strict_types=1);

namespace App\ConvenzioniTesi;

/** Valori fissi delle convenzioni per la tesi presso enti e aziende: stati dell'iter, cartelle, durata e titoli delle persone. */
final class Costanti
{
    /** File firmati dall'azienda e dal Direttore (cartelle bloccate al web: si scaricano solo dal pannello o dalla pagina con il link personale). */
    public const DIR_FIRMATE = 'uploads/convenzioni_tesi/firmate/';
    public const DIR_DEFINITIVE = 'uploads/convenzioni_tesi/definitive/';
    public const MAX_FILE = 10 * 1024 * 1024;

    /** Il modello del Dipartimento (Word) nella cartella dei modelli. */
    public const MODELLO = 'modelli_documenti/convenzione_tesi.docx';

    /** Durata: l'art. 10 del modello dice 5 anni dalla data di decorrenza. */
    public const DURATA_ANNI = 5;

    /**
     * La validità con cui si registra la convenzione: le date decise dall'ufficio restano; quelle che mancano si propongono (dal = data del protocollo,
     * al = DURATA_ANNI anni dopo meno un giorno). Chi chiama controlla che «al» non preceda «dal».
     *
     * @return array{0: string, 1: string} [dal, al] in formato AAAA-MM-GG
     */
    public static function validita(?string $dal, ?string $al, string $dataProtocollo): array
    {
        $data = static fn (?string $x): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $x) === 1 ? (string) $x : '';
        $dal = $data($dal) ?: $dataProtocollo;
        $al = $data($al) ?: date('Y-m-d', (int) strtotime($dal . ' +' . self::DURATA_ANNI . ' years -1 day'));

        return [$dal, $al];
    }

    // Stati dell'iter
    public const INVITATA = 'invitata';              // il link è partito, l'azienda non ha ancora compilato
    public const COMPILATA = 'compilata';            // dati inseriti: l'azienda scarica la convenzione, la firma e la ricarica
    public const MODIFICHE = 'modifiche';            // l'azienda ha proposto modifiche agli articoli: l'ufficio le valuta (l'azienda non può firmare)
    public const RISPOSTA = 'risposta';              // l'ufficio ha risposto alle modifiche: l'azienda le vede e le conferma o le cambia
    public const CARICATA = 'caricata';              // convenzione firmata dall'azienda: da protocollare in entrata
    public const IN_CARICO = 'in_carico';            // protocollo in entrata registrato, il Direttore non è stato ancora raggiunto
    public const DA_FIRMARE = 'da_firmare';          // dal Direttore per la firma
    public const FIRMATA = 'firmata_direttore';      // firmata dal Direttore: da protocollare in uscita
    public const RIFIUTATA = 'rifiutata';            // l'ufficio ha rifiutato il file dell'azienda (con motivo): ne carica un altro
    public const PROTOCOLLATA = 'protocollata';      // stipulata: in archivio
    public const IN_TITULUS = 'in_titulus';          // iter «approva e firma»: il Direttore la firma in Titulus

    /** Stati in cui le persone dell'ufficio hanno qualcosa da fare. */
    /**
     * I passi dell'iter, con le stesse parole nel pannello dell'ufficio (admin/convenzioni_tesi.php, titoli delle fasi) e nella pagina dell'azienda (convenzione_tesi.php,
     * ui_passi): chi guarda da una parte e dall'altra legge lo stesso passo.
     */
    public const PASSI = [
        'In corso con l\'azienda: dati, firma e caricamento',
        'Firmata dall\'azienda: da controllare e prendere in carico',
        'Dal Direttore per la firma',
        'Firmata dal Direttore: protocollo in uscita',
        'Stipulata: in archivio e nell\'elenco pubblico',
    ];

    /** Il nome del terzo passo quando il Direttore firma in Titulus e non nel portale. */
    public const PASSO_IN_TITULUS = 'In firma in Titulus';

    public const PASSO_REPERTORIATA = 'Firmata e repertoriata';

    /**
     * I passi per quella convenzione: se passa dall'iter di Titulus (in firma lì, o conclusa lì senza riserva) il Direttore non firma nel portale e
     * non c'è un protocollo in uscita da fare.
     *
     * @param array<string, mixed> $c riga di convenzioni_tesi (stato, iter_il, iter_riserva)
     * @return list<string>
     */
    public static function passi(array $c = []): array
    {
        $passi = self::PASSI;
        if ((string) ($c['stato'] ?? '') === self::IN_TITULUS || (!empty($c['iter_il']) && (string) ($c['iter_riserva'] ?? '') === '')) {
            $passi[2] = self::PASSO_IN_TITULUS;
            $passi[3] = self::PASSO_REPERTORIATA;
        }

        return $passi;
    }

    public const DA_FARE_UFFICIO =[self::MODIFICHE, self::CARICATA, self::IN_CARICO, self::FIRMATA];

    public const ORIGINE_INVITO = 'invito';
    public const ORIGINE_PUBBLICA = 'pubblica';
    public const ORIGINE_ARCHIVIO = 'archivio';
    /** Lo studente ha invitato l'azienda dalla sua pratica di tesi. */
    public const ORIGINE_STUDENTE = 'studente';

    /** Come si presentano gli stati nel pannello: [etichetta, colore bootstrap]. */
    public const ETICHETTE = [
        self::INVITATA => ['Invitata: attende i dati', 'secondary'],
        self::COMPILATA => ['Compilata: attende il PDF firmato', 'secondary'],
        self::MODIFICHE => ['Modifiche da valutare', 'danger'],
        self::RISPOSTA => ['Risposta data: attende l\'azienda', 'info'],
        self::CARICATA => ['Da prendere in carico', 'danger'],
        self::IN_TITULUS => [self::PASSO_IN_TITULUS, 'info'],
        self::IN_CARICO => ['Da mandare al Direttore', 'danger'],
        self::DA_FIRMARE => ['Dal Direttore per la firma', 'warning'],
        self::FIRMATA => ['Firmata: da protocollare', 'success'],
        self::RIFIUTATA => ['Rifiutata: attende un nuovo file', 'secondary'],
        self::PROTOCOLLATA => ['Stipulata', 'success'],
    ];

    /** Titolo del Direttore nel testo della convenzione. */
    public const TITOLI_DIRETTORE = ['Prof.' => 'Prof.', 'Prof.ssa' => 'Prof.ssa', 'Dott.' => 'Dott.', 'Dott.ssa' => 'Dott.ssa', 'Ing.' => 'Ing.'];

    /** La scelta del campo «Azienda convenzionata» di una pratica di tesi per chi non trova la propria azienda nell'elenco. */
    public const ALTRA_AZIENDA = 'Altra azienda o ente (non ancora convenzionato)';

    /** Forma di rivolgersi al rappresentante dell'azienda nel testo («rappresentato/a dal/la …»). */
    public const TITOLI = ['Dott.' => 'Dott.', 'Dott.ssa' => 'Dott.ssa', 'Prof.' => 'Prof.', 'Prof.ssa' => 'Prof.ssa', 'Ing.' => 'Ing.', 'Avv.' => 'Avv.', 'Sig.' => 'Sig.', 'Sig.ra' => 'Sig.ra'];
}
