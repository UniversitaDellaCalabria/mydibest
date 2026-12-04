<?php

declare(strict_types=1);

namespace App\Amministrazione;

use App\Auth\Abilitazioni\AbilitazioniRepository;
use App\Auth\Pubblico;

/**
 * Chi può entrare nel modulo «Amministrazione» del pannello e fare cosa: una regola sola per le pagine (admin/amministrazione.php,
 * admin/pubblicazioni.php, admin/admin_header.php) e per ServizioPubblicazioni::puoGestire.
 *
 * - puoTutto: gli amministratori e chi ha l'abilitazione «Modulo Amministrazione» (tutto il modulo: modulistica, impostazioni, richieste);
 * - puoPubblicazioni: chi può tutto e chi ha solo «Amministrazione · Richieste di pubblicazione» (abilitazione parziale, quella che
 *   esisteva già quando le richieste erano un modulo a sé);
 * - puoModulistica: chi può tutto e chi ha solo «Amministrazione · Modulistica» (i documenti e le procedure del personale);
 * - puoSos: chi può tutto e chi ha solo «Amministrazione · SOS aule»;
 * - puoEntrare: chi ha almeno una di queste;
 * - puoScheda: le schede di amministrazione.php. «home» (Cosa devo fare) si apre a chi può entrare, ma ci vede solo le voci delle
 *   sue parti; «modulistica» a chi può la modulistica; tutte le altre schede sono solo per chi può tutto.
 *
 * Le abilitazioni sono perimetri «modulo_…» con pagina_id 0 (come gli altri moduli, ServizioAbilitazioni::haModulo): lo stesso nome
 * legato a un'area non vale. valuta() è la regola vera, senza database: si prova da sola.
 */
final class PermessiAmministrazione
{
    /** L'abilitazione al modulo intero. */
    public const MODULO = 'modulo_amministrazione';
    /** L'abilitazione parziale: solo le richieste di pubblicazione. */
    public const MODULO_PUBBLICAZIONI = 'modulo_pubblicazioni';
    /** L'abilitazione parziale: solo la Modulistica amministrativa. */
    public const MODULISTICA = 'amm_modulistica';
    /** L'abilitazione parziale: solo SOS aule. */
    public const SOS = 'amm_sos';
    /** Le schede di amministrazione.php aperte anche a chi ha solo le richieste di pubblicazione. */
    public const SCHEDE_PARZIALE = ['home'];

    public function __construct(private AbilitazioniRepository $abilitazioni)
    {
    }

    /** Amministratore o abilitato a tutto il modulo. @param array<string, mixed>|null $utente la riga di utenti */
    public function puoTutto(?array $utente): bool
    {
        return $this->calcola($utente)['tutto'];
    }

    /** Può lavorare le richieste di pubblicazione: chi può tutto e chi ha la sola abilitazione parziale. @param array<string, mixed>|null $utente */
    public function puoPubblicazioni(?array $utente): bool
    {
        return $this->calcola($utente)['pubblicazioni'];
    }

    /** La Modulistica amministrativa: chi può tutto e chi ha la sola abilitazione parziale. @param array<string, mixed>|null $utente */
    public function puoModulistica(?array $utente): bool
    {
        return $this->calcola($utente)['modulistica'];
    }

    /** SOS aule (la configurazione nel pannello): chi può tutto e chi ha la sola abilitazione parziale. @param array<string, mixed>|null $utente */
    public function puoSos(?array $utente): bool
    {
        return $this->calcola($utente)['sos'];
    }

    /** Entra nel modulo (almeno una delle abilitazioni). @param array<string, mixed>|null $utente */
    public function puoEntrare(?array $utente): bool
    {
        return in_array(true, $this->calcola($utente), true);
    }

    /**
     * Può aprire la scheda di amministrazione.php: «home» a chi entra nel modulo, le altre schede solo a chi può tutto.
     *
     * @param array<string, mixed>|null $utente
     */
    public function puoScheda(?array $utente, string $scheda): bool
    {
        if (in_array($scheda, self::SCHEDE_PARZIALE, true)) {
            return $this->puoEntrare($utente);
        }

        return $scheda === 'modulistica' ? $this->puoModulistica($utente) : $this->puoTutto($utente);
    }

    /**
     * La regola, senza database.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @param list<array{tipo: string, pagina_id: int}> $ambiti i perimetri dell'utente (AbilitazioniRepository::ambitiDi)
     * @return array{tutto: bool, pubblicazioni: bool, modulistica: bool, sos: bool}
     */
    public static function valuta(?array $utente, array $ambiti): array
    {
        if ($utente === null || empty($utente['id'])) {
            return self::niente();
        }
        $tutto = self::eAmministratore($utente);
        $interi = []; // i perimetri «interi» (pagina_id 0) che la persona ha
        foreach ($ambiti as $a) {
            if ($a['pagina_id'] === 0) {
                $interi[$a['tipo']] = true;
            }
        }
        $tutto = $tutto || isset($interi[self::MODULO]);

        return [
            'tutto' => $tutto,
            'pubblicazioni' => $tutto || isset($interi[self::MODULO_PUBBLICAZIONI]),
            'modulistica' => $tutto || isset($interi[self::MODULISTICA]),
            'sos' => $tutto || isset($interi[self::SOS]),
        ];
    }

    /** @return array{tutto: bool, pubblicazioni: bool, modulistica: bool, sos: bool} */
    private static function niente(): array
    {
        return ['tutto' => false, 'pubblicazioni' => false, 'modulistica' => false, 'sos' => false];
    }

    /** @param array<string, mixed> $utente */
    private static function eAmministratore(array $utente): bool
    {
        // Pubblico::ammesso con nessun profilo ammette solo gli amministratori (ruolo 1, anche secondario)
        return Pubblico::ammesso(['profili' => []], $utente);
    }

    /**
     * @param array<string, mixed>|null $utente
     * @return array{tutto: bool, pubblicazioni: bool, modulistica: bool, sos: bool}
     */
    private function calcola(?array $utente): array
    {
        if ($utente === null || empty($utente['id'])) {
            return self::niente();
        }
        // Gli amministratori hanno già tutto: niente interrogazione del database
        $ambiti = self::eAmministratore($utente) ? [] : $this->abilitazioni->ambitiDi((int) $utente['id']);

        return self::valuta($utente, $ambiti);
    }
}
