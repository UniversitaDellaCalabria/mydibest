<?php

declare(strict_types=1);

namespace Unical\USign;

/** Dagli errori di U-Sign a una frase in italiano. */
final class MessaggiErrore
{
    /** La codifica pubblicata nelle guide */
    public const CONFIRMA = [
        'GENERIC_ERROR' => 'Errore generico.',
        'CONFIRMA_TRANSACTION_ERROR_GENERIC' => 'Errore durante la creazione della transazione.',
        'CONFIRMA_SIGN_ERROR_GENERIC' => 'Errore durante la firma del processo.',
        'CONFIRMA_ERROR_404' => 'Il servizio di firma Confirma non è al momento raggiungibile.',
        'CONFIRMA_ERROR_0' => 'Errore generico del servizio di firma Confirma.',
        'CONFIRMA_ERROR_2' => 'La transazione indicata non esiste.',
        'CONFIRMA_ERROR_3' => 'L\'utenza non è autorizzata ad accedere alla transazione.',
        'CONFIRMA_ERROR_4' => 'Il processo di firma è fallito.',
        'CONFIRMA_ERROR_5' => 'Il processo di firma è fallito.',
        'CONFIRMA_ERROR_12' => 'Le credenziali di firma sono state bloccate.',
        'CONFIRMA_ERROR_20' => 'PIN errato.',
        'CONFIRMA_ERROR_21' => 'OTP errato.',
        'CONFIRMA_ERROR_22' => 'PIN errato.',
        'CONFIRMA_ERROR_24' => 'Il tipo di OTP indicato è diverso da quello impostato per l\'utente.',
        'CONFIRMA_ERROR_50' => 'Il certificato di firma non è valido.',
        'CONFIRMA_ERROR_1001' => 'Formato della richiesta errato.',
        'CONFIRMA_ERROR_1006' => 'Formato della richiesta errato.',
        'CONFIRMA_ERROR_1002' => 'La transazione non contiene documenti.',
        'CONFIRMA_ERROR_1300' => 'Configurazione errata del servizio di firma.',
        'CONFIRMA_SEND_OTP_ERROR' => 'Errore durante l\'invio dell\'OTP.',
    ];

    /** Frasi riconosciute nel testo di U-Sign (espressione => traduzione). L'ordine conta: i file prima dei processi. */
    private const CASI = [
        '/not defined in u-?sign/i' => 'L\'utente indicato non esiste su U-Sign (controlla l\'indirizzo email, o le credenziali dell\'utenza).',
        '/is not enabled/i' => 'L\'utente non è abilitato alla firma su U-Sign (controlla l\'indirizzo email).',
        '/(doesn\'t|does not) have a certificate/i' => 'L\'utente non ha un certificato di firma remota su U-Sign.',
        '/no user associated|user associated with the process is not/i' => 'Il processo non risulta assegnato ad alcun utente.',
        '/token and file mismatch/i' => 'Il file non appartiene a questo processo.',
        '/unable to download file|file with id \S+\s+(doesn\'t|does not)\s+exists?/i' => 'Il file richiesto non esiste su U-Sign.',
        '/process not found|any process was found|process.{0,100}(doesn\'t|does not)\s+exists?/is' => 'Il processo di firma non esiste più su U-Sign.',
    ];

    public static function codiceConfirma(string $testo): ?string
    {
        return preg_match('/\b(CONFIRMA_[A-Z0-9_]+|GENERIC_ERROR)\b/', $testo, $m) === 1 ? $m[1] : null;
    }

    public static function traduci(int $codice, string $messaggio, string $descrizione = ''): string
    {
        $testo = trim($messaggio . ' ' . $descrizione);
        $confirma = self::codiceConfirma($testo);
        if ($confirma !== null && isset(self::CONFIRMA[$confirma])) {
            return self::CONFIRMA[$confirma];
        }
        if ($codice === 401) {
            return 'U-Sign ha rifiutato l\'utenza applicativa: controlla utente e password.';
        }
        if ($codice === 403) {
            return 'L\'utenza applicativa non ha il permesso per questa operazione su U-Sign.';
        }
        foreach (self::CASI as $espressione => $frase) {
            if (preg_match($espressione, $testo) === 1) {
                return $frase;
            }
        }
        if ($codice === 404) {
            return 'U-Sign non ha trovato quello che è stato chiesto (404): controlla l\'indirizzo del servizio.';
        }

        $dettaglio = trim(implode(' — ', array_filter([$messaggio, $descrizione], static fn (string $s): bool => $s !== '')));
        if (strlen($dettaglio) > 300) {
            // Taglio che non spezza un carattere UTF-8, senza richiedere mbstring
            $dettaglio = (preg_match('/^.{0,300}/su', $dettaglio, $m) === 1 ? $m[0] : substr($dettaglio, 0, 300)) . '…';
        }

        return 'U-Sign ha risposto con un errore (codice ' . $codice . ')' . ($dettaglio !== '' ? ': ' . $dettaglio : '.');
    }
}
