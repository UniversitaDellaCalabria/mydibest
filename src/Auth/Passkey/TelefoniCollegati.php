<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Auth\DopoAccesso;
use App\Auth\LimiteRichieste;
use App\Auth\Sessione;
use App\Auth\SimulazioneAccesso;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Core\Orologio;

/**
 * La vita dei gettoni di «Resta collegato su questo telefono»: nascono con una passkey, valgono 12 mesi dall'attivazione, si rinnovano a ogni
 * rientro e si cancellano con «Esci», quando sul telefono entra un'altra persona, con «Scollega» dal profilo o alla scadenza.
 * Durante «Entra come…» non si crea, non si usa e non si cancella niente.
 */
final class TelefoniCollegati implements DopoAccesso
{
    public const DURATA = '+12 months';
    /** Gettoni sconosciuti ammessi da un indirizzo in un quarto d'ora (dietro l'indirizzo dell'Ateneo stanno in tanti: contano solo quelli sbagliati). */
    private const SBAGLIATI = 20;
    private const FINESTRA = 900;
    private const LIMITE = 'gettone_rientro';

    public function __construct(
        private SessioniRicordateRepository $sessioni,
        private PasskeyRepository $passkey,
        private UtenteRepository $utenti,
        private CookieRientro $cookie,
        private Sessione $sessione,
        private Orologio $orologio,
        private LimiteRichieste $limite,
        private IndirizzoClient $indirizzo,
    ) {
    }

    public function inSimulazione(): bool
    {
        return $this->sessione->leggi(SimulazioneAccesso::CHIAVE) !== null;
    }

    /** L'account può restare collegato? No se non c'è più, o se la sua scheda di Ateneo non è più attiva. */
    public function puoRestare(?array $utente): bool
    {
        if ($utente === null) {
            return false;
        }
        $persona = trim((string) ($utente['persona_id'] ?? ''));

        return $persona === '' || !$this->utenti->schedaNonAttiva($persona);
    }

    /**
     * Il gettone di questo telefono con la sua persona e la sua passkey, se valgono ancora. Un gettone che non vale più (scaduto, cancellato,
     * account disattivato, passkey tolta) sparisce dal telefono e dal database.
     *
     * @return array{riga: array<string, mixed>, utente: array<string, mixed>, passkey: array<string, mixed>}|null
     */
    public function questo(): ?array
    {
        if ($this->inSimulazione()) {
            return null;
        }
        $gettone = $this->cookie->gettone();
        if ($gettone === '') {
            return null;
        }
        $ip = (string) $this->indirizzo->ip();
        if ($this->limite->bloccato($ip, self::LIMITE, self::SBAGLIATI, self::FINESTRA)) {
            return null; // troppi tentativi: non si guarda nemmeno, e il cookie resta dov'è
        }
        $riga = Gettone::ben_formato($gettone) ? $this->sessioni->perImpronta(Gettone::impronta($gettone)) : null;
        if ($riga === null || !hash_equals((string) $riga['impronta'], Gettone::impronta($gettone))) {
            $this->limite->registra($ip, self::LIMITE);
            $this->cookie->togliGettone();

            return null;
        }
        $utente = $this->utenti->perId((int) $riga['utente_id']);
        $passkey = $this->passkey->perId((int) $riga['passkey_id']);
        if ((string) $riga['scade_il'] <= $this->ora() || !$this->puoRestare($utente) || $passkey === null || (int) $passkey['utente_id'] !== (int) $riga['utente_id']) {
            $this->sessioni->elimina((int) $riga['id']);
            $this->cookie->togliGettone();

            return null;
        }

        return ['riga' => $riga, 'utente' => $utente, 'passkey' => $passkey];
    }

    /** Collega questo telefono con quella passkey, per 12 mesi da adesso. I gettoni di prima di questo telefono o di quella passkey spariscono. */
    public function attiva(int $utenteId, int $passkeyId, string $agente): void
    {
        if ($this->inSimulazione()) {
            return;
        }
        $this->togliGettoneDiQuesto();
        $this->sessioni->eliminaPerPasskey($passkeyId);
        $this->sessioni->eliminaScadute($utenteId, $this->ora());

        $gettone = Gettone::nuovo();
        $scade = $this->orologio->adesso()->modify(self::DURATA);
        $this->sessioni->crea($utenteId, Gettone::impronta($gettone), $passkeyId, $this->ora(), $scade->format('Y-m-d H:i:s'), $agente);
        $this->cookie->scriviGettone($gettone, $scade->getTimestamp());
        $this->cookie->togliRimando();
    }

    /**
     * Dopo un rientro: gettone nuovo, il vecchio non vale più, la scadenza resta quella dell'attivazione.
     *
     * @param array<string, mixed> $riga la riga di questo(), prima del rinnovo
     *
     * @return bool false se intanto il gettone era già stato usato
     */
    public function rinnova(array $riga): bool
    {
        if ($this->inSimulazione()) {
            return false;
        }
        $gettone = Gettone::nuovo();
        if (!$this->sessioni->rinnova((int) $riga['id'], (string) $riga['impronta'], Gettone::impronta($gettone), $this->ora())) {
            return false;
        }
        $this->cookie->scriviGettone($gettone, (int) strtotime((string) $riga['scade_il']));

        return true;
    }

    /** «Esci»: il telefono non resta collegato. La passkey resta e si riusa alla prossima attivazione. */
    public function esci(): void
    {
        if (!$this->inSimulazione()) {
            $this->togliGettoneDiQuesto();
            $this->cookie->togliRimando();
        }
    }

    /** Sul telefono è entrata una persona: se il gettone è di un'altra, sparisce. */
    public function entrata(int $utenteId): void
    {
        if ($this->inSimulazione()) {
            return;
        }
        $this->cookie->togliRimando();
        $gettone = $this->cookie->gettone();
        if ($gettone === '') {
            return;
        }
        $riga = Gettone::ben_formato($gettone) ? $this->sessioni->perImpronta(Gettone::impronta($gettone)) : null;
        if ($riga === null || (int) $riga['utente_id'] !== $utenteId) {
            if ($riga !== null) {
                $this->sessioni->elimina((int) $riga['id']);
            }
            $this->cookie->togliGettone();
        }
    }

    /**
     * I telefoni collegati di una persona, per il profilo.
     *
     * @return list<array{id: int, modello: string, attivato: string, ultimo: string, scade: string, questo: bool}>
     */
    public function elenco(int $utenteId): array
    {
        $gettone = $this->cookie->gettone();
        $mio = Gettone::ben_formato($gettone) ? Gettone::impronta($gettone) : '';
        $out = [];
        foreach ($this->sessioni->diUtente($utenteId, $this->ora()) as $r) {
            $out[] = [
                'id' => (int) $r['id'],
                'modello' => self::modello((string) $r['agente']),
                'attivato' => (string) $r['creata_il'],
                'ultimo' => (string) ($r['ultimo_uso_il'] ?: $r['creata_il']),
                'scade' => (string) $r['scade_il'],
                'questo' => $mio !== '' && hash_equals((string) $r['impronta'], $mio),
            ];
        }

        return $out;
    }

    /** «Scollega» un telefono: via il gettone e la sua passkey. Solo tra quelli della persona. */
    public function scollega(int $utenteId, int $id): bool
    {
        if ($this->inSimulazione()) {
            return false;
        }
        foreach ($this->sessioni->diUtente($utenteId, $this->ora()) as $r) {
            if ((int) $r['id'] !== $id) {
                continue;
            }
            if (hash_equals((string) $r['impronta'], Gettone::impronta($this->cookie->gettone()))) {
                $this->cookie->togliGettone();
            }
            $this->sessioni->eliminaPerPasskey((int) $r['passkey_id']);
            $this->passkey->elimina((int) $r['passkey_id']);

            return true;
        }

        return false;
    }

    /** «Scollega tutti»: via tutti i gettoni e tutte le passkey della persona, anche quelle senza un telefono collegato. */
    public function scollegaTutti(int $utenteId): bool
    {
        if ($this->inSimulazione()) {
            return false;
        }
        $gettone = $this->cookie->gettone();
        $riga = Gettone::ben_formato($gettone) ? $this->sessioni->perImpronta(Gettone::impronta($gettone)) : null;
        if ($riga !== null && (int) $riga['utente_id'] === $utenteId) {
            $this->cookie->togliGettone();
        }
        $this->sessioni->eliminaDiUtente($utenteId);
        $this->passkey->eliminaDiUtente($utenteId);

        return true;
    }

    /** Il telefono scritto come lo riconosce la persona, dall'intestazione User-Agent. */
    public static function modello(string $agente): string
    {
        // davanti, tra parentesi quadre, il modello detto dal telefono stesso (User-Agent Client Hints, mandato dalla pagina)
        if (preg_match('/^\[([^\]]{1,60})\]/', $agente, $m) === 1) {
            return trim($m[1]);
        }
        if (preg_match('/\((?:Linux; )?Android [\d.]+; ([^);]+)/', $agente, $m) === 1) {
            $modello = trim((string) preg_replace('/\s+Build\/.*$/', '', $m[1]));

            // Chrome nasconde il modello e scrive «K» (User-Agent ridotto)
            return $modello === 'K' || $modello === '' ? 'Telefono o tablet Android' : $modello;
        }
        foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Telefono o tablet Android', 'Windows' => 'Computer Windows', 'Mac OS' => 'Mac'] as $segno => $nome) {
            if (str_contains($agente, $segno)) {
                return $nome;
            }
        }

        return 'Dispositivo';
    }

    private function togliGettoneDiQuesto(): void
    {
        $gettone = $this->cookie->gettone();
        if ($gettone === '') {
            return;
        }
        if (Gettone::ben_formato($gettone)) {
            $this->sessioni->eliminaPerImpronta(Gettone::impronta($gettone));
        }
        $this->cookie->togliGettone();
    }

    private function ora(): string
    {
        return $this->orologio->adesso()->format('Y-m-d H:i:s');
    }
}
