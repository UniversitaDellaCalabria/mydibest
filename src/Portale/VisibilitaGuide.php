<?php

declare(strict_types=1);

namespace App\Portale;

use App\Auth\Pubblico;

/**
 * Chi può vedere ogni guida «Come si fa» (guida.php, la ricerca del sito): ogni guida è per un pubblico, e le altre non la vedono né nell'elenco né aprendo
 * l'indirizzo. Usa gli stessi profili del resto del sito (App\Auth\Pubblico), così «studenti», «docenti», «PTA» e «esterni» vogliono dire qui quello che
 * dicono per le risorse e per MyForms.
 *
 * - Una guida si vede se l'utente ha almeno uno dei suoi profili. Chi non ha fatto l'accesso ha il solo profilo «anonimi»: lo hanno nell'elenco solo le
 *   guide per gli esterni (scuole e aziende), perché chi ne ha bisogno può non avere un account (la convenzione di tesi parte da una pagina pubblica).
 * - Gli amministratori e i gestori (ruolo 1 o 2, anche secondario) vedono tutte le guide, come per le voci di menu.
 * - Una guida che non compare in PROFILI è per i soli amministratori: nessuna guida nuova esce per sbaglio. VisibilitaGuideTest fa fallire la prova se ne manca una.
 *
 * Senza stato e senza database (i profili li ricava Pubblico::profiliUtente dai gruppi, che chi chiama legge con App\Auth\GruppiUtente).
 */
final class VisibilitaGuide
{
    /** Le guide per gli esterni: anche per chi non ha fatto l'accesso. */
    private const ESTERNI = [Pubblico::ANONIMI, Pubblico::ESTERNI];

    /** @var array<string, list<string>> guida => profili che la vedono ([] = solo amministratori) */
    private const PROFILI = [
        // studenti
        'studente' => [Pubblico::STUDENTI],
        'tutor' => [Pubblico::STUDENTI],
        'sos_studente' => [Pubblico::STUDENTI],
        // docenti
        'docente' => [Pubblico::DOCENTI],
        'direttore' => [Pubblico::DOCENTI],
        'sos' => [Pubblico::DOCENTI],
        // docenti e personale tecnico amministrativo
        'pubblicazione' => [Pubblico::PERSONALE],
        'approvazione' => [Pubblico::PERSONALE],
        'pubblicazioni' => [Pubblico::PERSONALE],
        'consiglio' => [Pubblico::PERSONALE],
        'risorsa' => [Pubblico::PERSONALE],
        'assistenza' => [Pubblico::PERSONALE],
        'myforms' => [Pubblico::PERSONALE],
        'amministrazione' => [Pubblico::PERSONALE],
        'sos_gestione' => [Pubblico::PERSONALE],
        // personale tecnico amministrativo
        'protocollo' => [Pubblico::PTA],
        'referente' => [Pubblico::PTA],
        'convenzioni_tesi' => [Pubblico::PTA],
        'sos_referente' => [Pubblico::PTA],
        'amministratore' => [Pubblico::PTA],
        // scuole, aziende ed esterni (anche senza accesso)
        'scuola' => [Pubblico::SCUOLE, ...self::ESTERNI],
        'elenco' => [Pubblico::SCUOLE, ...self::ESTERNI],
        'azienda' => [Pubblico::AZIENDE, ...self::ESTERNI],
    ];

    /** Come si chiama ogni profilo quando si dice «per chi è la guida». */
    private const NOMI = [
        Pubblico::STUDENTI => 'Studenti',
        Pubblico::DOCENTI => 'Docenti',
        Pubblico::PTA => 'Personale tecnico amministrativo',
        Pubblico::PERSONALE => 'Docenti e personale tecnico amministrativo',
        Pubblico::SCUOLE => 'Scuole',
        Pubblico::AZIENDE => 'Aziende',
        Pubblico::ESTERNI => 'Esterni',
    ];

    /** @return list<string> i profili che vedono la guida; vuoto = solo gli amministratori (anche per una guida che non c'è) */
    public static function profili(string $chiave): array
    {
        return self::PROFILI[$chiave] ?? [];
    }

    /** @return list<string> le chiavi delle guide che hanno una regola (per la prova che le copre tutte) */
    public static function chiaviConRegola(): array
    {
        return array_keys(self::PROFILI);
    }

    /**
     * @param list<string> $profiliUtente da Pubblico::profiliUtente() (senza accesso: ['anonimi'])
     * @param bool $gestore amministratore o gestore: vede tutto
     */
    public static function puoVedere(string $chiave, array $profiliUtente, bool $gestore): bool
    {
        return $gestore || array_intersect($profiliUtente, self::profili($chiave)) !== [];
    }

    /**
     * Solo le guide che chi guarda può vedere, nello stesso ordine.
     *
     * @template T
     * @param array<string, T> $guide
     * @param list<string> $profiliUtente
     * @return array<string, T>
     */
    public static function visibili(array $guide, array $profiliUtente, bool $gestore): array
    {
        return array_filter($guide, static fn (string $chiave): bool => self::puoVedere($chiave, $profiliUtente, $gestore), ARRAY_FILTER_USE_KEY);
    }

    /** Ruolo 1 (amministratore) o 2 (gestore), principale o secondario: lo stesso criterio delle voci di menu (Visitatore::amministratore). @param array<string, mixed>|null $utente la riga di utenti */
    public static function eGestore(?array $utente): bool
    {
        if (!$utente || empty($utente['id'])) {
            return false;
        }
        $ruoli = array_merge([(string) ($utente['ruolo_id'] ?? '')], explode(',', (string) ($utente['ruoli_secondari'] ?? '')));

        return (bool) array_intersect(array_map('trim', $ruoli), ['1', '2']);
    }

    /** «Studenti», «Scuole ed esterni», «Docenti e personale tecnico amministrativo»: la frase che dice per chi è la guida. */
    public static function perChi(string $chiave): string
    {
        $nomi = [];
        foreach (self::profili($chiave) as $p) {
            if (isset(self::NOMI[$p])) {
                $nomi[] = self::NOMI[$p];
            }
        }
        if (!$nomi) {
            return 'Amministratori';
        }
        if (count($nomi) === 1) {
            return $nomi[0];
        }
        $ultimo = mb_strtolower((string) array_pop($nomi));
        $legame = str_starts_with($ultimo, 'e') ? ' ed ' : ' e ';

        return implode(', ', $nomi) . $legame . $ultimo;
    }

    /** La guida è per chi non ha fatto l'accesso? Allora chi non è entrato la vede (e non serve chiedergli di accedere). */
    public static function ancheSenzaAccesso(string $chiave): bool
    {
        return in_array(Pubblico::ANONIMI, self::profili($chiave), true);
    }
}
