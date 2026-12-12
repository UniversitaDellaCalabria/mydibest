<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Assistenza\Push\CurvaEc;
use App\Auth\LimiteRichieste;
use App\Auth\Saml\AccessoSso;
use App\Core\Orologio;

/**
 * Le due strade della passkey: attivare «Resta collegato» (chi è entrato crea una passkey, o riusa quella che il telefono ha già) e rientrare
 * (chi non ha più la sessione firma con la passkey del telefono collegato). Ogni metodo che riceve la risposta del telefono torna null se è andata,
 * altrimenti il messaggio per la persona; il motivo vero di un rifiuto va nel registro degli errori.
 */
final class ServizioPasskey
{
    public const MESSAGGIO_TROPPI = 'Troppi tentativi: riprova tra un quarto d\'ora, o entra con le credenziali di Ateneo.';
    public const MESSAGGIO_NON_RIUSCITA = 'La conferma non è riuscita. Riprova.';
    public const MESSAGGIO_SCOLLEGATO = 'Questo telefono non è più collegato: entra con le credenziali di Ateneo.';

    private const SBAGLIATI = 10;
    private const FINESTRA = 900;
    private const LIMITE = 'firma_passkey';

    public function __construct(
        private WebAuthn $webauthn,
        private Sfida $sfida,
        private PasskeyRepository $passkey,
        private TelefoniCollegati $telefoni,
        private AccessoSso $sso,
        private LimiteRichieste $limite,
        private Orologio $orologio,
    ) {
    }

    /**
     * Le opzioni di navigator.credentials.create(), con i byte in base64url.
     *
     * @param array<string, mixed> $utente riga di utenti
     *
     * @return array<string, mixed>
     */
    public function opzioniCreazione(array $utente): array
    {
        $id = (int) $utente['id'];
        $nome = trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? ''));

        return [
            'challenge' => $this->sfida->nuova('registra:' . $id),
            'rp' => ['id' => $this->webauthn->rpId(), 'name' => 'MyDiBEST'],
            'user' => [
                'id' => $this->passkey->handle($id),
                'name' => trim((string) ($utente['email'] ?? '')) ?: ($nome ?: 'MyDiBEST'),
                'displayName' => $nome ?: 'MyDiBEST',
            ],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7]],
            'timeout' => 60000,
            'attestation' => 'none',
            'authenticatorSelection' => ['authenticatorAttachment' => 'platform', 'userVerification' => 'required', 'residentKey' => 'preferred'],
            // se il telefono ha già una di queste, create() si ferma e la pagina passa al riuso
            'excludeCredentials' => $this->credenziali($this->passkey->diUtente($id)),
        ];
    }

    /**
     * La passkey appena creata: si controlla, si salva e il telefono resta collegato.
     *
     * @param array<string, mixed> $utente
     * @param array<array-key, mixed> $risposta clientDataJSON e attestationObject in base64url
     */
    public function attiva(array $utente, array $risposta, string $ip, string $agente): ?string
    {
        $id = (int) $utente['id'];
        if (($no = $this->nonPuo($utente, $ip)) !== null) {
            return $no;
        }
        $sfida = $this->sfida->consuma('registra:' . $id);
        try {
            $nuova = $this->webauthn->registrazione(self::byte($risposta, 'clientDataJSON'), self::byte($risposta, 'attestationObject'), $sfida);
        } catch (PasskeyNonValida $e) {
            return $this->rifiuta('registrazione', $id, $ip, $e);
        }
        $passkeyId = $this->passkey->crea($id, $nuova['credenziale'], $nuova['chiave'], $nuova['contatore'], $agente, $this->ora());
        if ($passkeyId === 0) {
            return 'Questa passkey risulta già registrata. Riprova.';
        }
        $this->telefoni->attiva($id, $passkeyId, $agente);

        return null;
    }

    /** @return array<string, mixed>|null le opzioni di navigator.credentials.get() per riusare una passkey della persona; null se non ne ha */
    public function opzioniRiuso(int $utenteId): ?array
    {
        $sue = $this->passkey->diUtente($utenteId);

        return $sue === [] ? null : $this->opzioniFirma('riusa:' . $utenteId, $sue);
    }

    /**
     * Il telefono ha già la passkey (per esempio dopo «Esci»): con la sua firma il telefono torna collegato.
     *
     * @param array<string, mixed> $utente
     * @param array<array-key, mixed> $risposta id, clientDataJSON, authenticatorData e signature in base64url
     */
    public function riusa(array $utente, array $risposta, string $ip, string $agente): ?string
    {
        $id = (int) $utente['id'];
        if (($no = $this->nonPuo($utente, $ip)) !== null) {
            return $no;
        }
        $sfida = $this->sfida->consuma('riusa:' . $id);
        $passkey = $this->passkey->perCredenziale(self::testo($risposta, 'id'));
        try {
            if ($passkey === null || (int) $passkey['utente_id'] !== $id) {
                throw new PasskeyNonValida('Passkey sconosciuta o di un altro.');
            }
            $this->verificaFirma($passkey, $risposta, $sfida);
        } catch (PasskeyNonValida $e) {
            return $this->rifiuta('riuso', $id, $ip, $e);
        }
        $this->telefoni->attiva($id, (int) $passkey['id'], $agente);

        return null;
    }

    /** @return array<string, mixed>|null le opzioni di navigator.credentials.get() per rientrare da questo telefono; null se non è collegato */
    public function opzioniRientro(): ?array
    {
        $t = $this->telefoni->questo();

        return $t === null ? null : $this->opzioniFirma('entra', [$t['passkey']]);
    }

    /**
     * La firma del rientro: se è giusta il gettone si rinnova e la persona entra come con un accesso normale.
     *
     * @param array<array-key, mixed> $risposta id, clientDataJSON, authenticatorData e signature in base64url
     * @param callable(): void $dopoAccesso il cookie «uscito» da togliere (lo scrive il chiamante, come per saml_login.php)
     */
    public function rientra(array $risposta, string $ip, string $agente, callable $dopoAccesso): ?string
    {
        if ($this->limite->bloccato($ip, self::LIMITE, self::SBAGLIATI, self::FINESTRA)) {
            return self::MESSAGGIO_TROPPI;
        }
        $t = $this->telefoni->questo();
        $sfida = $this->sfida->consuma('entra');
        if ($t === null) {
            return self::MESSAGGIO_SCOLLEGATO;
        }
        $id = (int) $t['utente']['id'];
        try {
            if (!hash_equals((string) $t['passkey']['credential_id'], self::testo($risposta, 'id'))) {
                throw new PasskeyNonValida('Passkey diversa da quella di questo telefono.');
            }
            $this->verificaFirma($t['passkey'], $risposta, $sfida);
        } catch (PasskeyNonValida $e) {
            return $this->rifiuta('rientro', $id, $ip, $e);
        }
        if (!$this->telefoni->rinnova($t['riga']) || !$this->sso->rientra($id, $ip, $agente)) {
            return self::MESSAGGIO_SCOLLEGATO;
        }
        $dopoAccesso();

        return null;
    }

    /**
     * @param array<string, mixed> $passkey
     * @param array<array-key, mixed> $risposta
     *
     * @throws PasskeyNonValida
     */
    private function verificaFirma(array $passkey, array $risposta, string $sfida): void
    {
        $contatore = $this->webauthn->asserzione(
            self::byte($risposta, 'clientDataJSON'),
            self::byte($risposta, 'authenticatorData'),
            self::byte($risposta, 'signature'),
            $sfida,
            (string) $passkey['chiave_pubblica'],
            (int) $passkey['contatore'],
        );
        $this->passkey->segnaUso((int) $passkey['id'], $contatore, $this->ora());
    }

    /**
     * @param list<array<string, mixed>> $passkey
     *
     * @return array<string, mixed>
     */
    private function opzioniFirma(string $scopo, array $passkey): array
    {
        return [
            'challenge' => $this->sfida->nuova($scopo),
            'rpId' => $this->webauthn->rpId(),
            'allowCredentials' => $this->credenziali($passkey),
            'userVerification' => 'required',
            'timeout' => 60000,
        ];
    }

    /**
     * @param list<array<string, mixed>> $passkey
     *
     * @return list<array{type: string, id: string}>
     */
    private function credenziali(array $passkey): array
    {
        return array_map(static fn (array $p): array => ['type' => 'public-key', 'id' => (string) $p['credential_id']], $passkey);
    }

    /** @param array<string, mixed> $utente */
    private function nonPuo(array $utente, string $ip): ?string
    {
        if ($this->telefoni->inSimulazione()) {
            return 'Durante «Entra come…» non si collega nessun telefono.';
        }
        if (!$this->telefoni->puoRestare($utente)) {
            return 'Il tuo account non risulta più attivo in Ateneo: il telefono non si può collegare.';
        }

        return $this->limite->bloccato($ip, self::LIMITE, self::SBAGLIATI, self::FINESTRA) ? self::MESSAGGIO_TROPPI : null;
    }

    private function rifiuta(string $cosa, int $utenteId, string $ip, PasskeyNonValida $e): string
    {
        $this->limite->registra($ip, self::LIMITE);
        error_log('[Passkey] ' . $cosa . ' rifiutato (utente ' . $utenteId . '): ' . $e->getMessage());

        return self::MESSAGGIO_NON_RIUSCITA;
    }

    /** @param array<array-key, mixed> $risposta */
    private static function testo(array $risposta, string $campo): string
    {
        $v = $risposta[$campo] ?? '';

        return is_string($v) ? $v : '';
    }

    /** @param array<array-key, mixed> $risposta */
    private static function byte(array $risposta, string $campo): string
    {
        return CurvaEc::b64uDecodifica(self::testo($risposta, $campo));
    }

    private function ora(): string
    {
        return $this->orologio->adesso()->format('Y-m-d H:i:s');
    }
}
