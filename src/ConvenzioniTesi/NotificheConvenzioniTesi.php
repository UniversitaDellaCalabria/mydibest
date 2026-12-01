<?php

declare(strict_types=1);

namespace App\ConvenzioniTesi;

use App\Core\Sito;
use App\Email\InvioEmail;

/**
 * Le email dell'iter delle convenzioni di tesi: all'azienda, all'ufficio e al Direttore.
 * I testi stanno nel catalogo (CatalogoConvenzioni) e si modificano dalla pagina «Testi delle email» del pannello.
 */
final class NotificheConvenzioniTesi
{
    public function __construct(private InvioEmail $invio, private Sito $sito)
    {
    }

    private function h(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    public function linkAzienda(string $token): string
    {
        return $this->sito->urlBase() . '/convenzione_tesi.php?t=' . urlencode($token);
    }

    public function linkPannello(): string
    {
        return $this->sito->urlBase() . '/admin/convenzioni_tesi.php';
    }

    /** @param array<string, scalar|null> $dati */
    private function scrivi(string $a, string $chiave, array $dati, string $link): bool
    {
        return filter_var($a, FILTER_VALIDATE_EMAIL) !== false && $this->invio->invia($a, $chiave, $dati, $link);
    }

    /** @param list<string> $destinatari @param array<string, scalar|null> $dati @return int quante email sono partite */
    private function alUfficio(array $destinatari, string $chiave, array $dati): int
    {
        $n = 0;
        foreach (array_unique(array_map('strtolower', $destinatari)) as $a) {
            if ($this->scrivi($a, $chiave, $dati, $this->linkPannello())) {
                ++$n;
            }
        }

        return $n;
    }

    private function nomeAzienda(string $azienda): string
    {
        return $azienda !== '' ? $azienda : 'azienda';
    }

    // ───────────── All'azienda ─────────────

    /** Il link per compilare la convenzione (invito dell'ufficio o richiesta dalla pagina pubblica). */
    public function invito(string $email, string $azienda, string $token, string $da = ''): bool
    {
        return $this->scrivi($email, 'tesi_invito', ['azienda' => $this->nomeAzienda($azienda)], $this->linkAzienda($token));
    }

    /** Alla richiesta ripetuta della stessa azienda si rimanda il link della pratica già aperta. */
    public function invitoRipreso(string $email, string $azienda, string $token): bool
    {
        return $this->scrivi($email, 'tesi_invito_ripreso', ['azienda' => $this->nomeAzienda($azienda)], $this->linkAzienda($token));
    }

    public function rispostaModifiche(string $email, string $azienda, string $token, bool $tutteAccettate): bool
    {
        return $this->scrivi($email, $tutteAccettate ? 'tesi_modifiche_accettate' : 'tesi_modifiche_risposta', ['azienda' => $azienda], $this->linkAzienda($token));
    }

    public function firmataRicevuta(string $email, string $azienda, string $token): bool
    {
        return $this->scrivi($email, 'tesi_firmata_ricevuta', ['azienda' => $azienda], $this->linkAzienda($token));
    }

    public function presaInCarico(string $email, string $azienda, string $token, string $protocollo): bool
    {
        return $this->scrivi($email, 'tesi_presa_in_carico', ['azienda' => $azienda, 'protocollo' => $protocollo], $this->linkAzienda($token));
    }

    public function rifiutata(string $email, string $azienda, string $token, string $motivo): bool
    {
        return $this->scrivi($email, 'tesi_rifiutata', ['azienda' => $azienda, 'motivo' => $motivo], $this->linkAzienda($token));
    }

    public function attiva(string $email, string $azienda, string $token, string $protocollo, string $dal, string $al): bool
    {
        return $this->scrivi($email, 'tesi_attiva', ['azienda' => $azienda, 'protocollo' => $protocollo, 'dal' => date('d/m/Y', (int) strtotime($dal)), 'al' => date('d/m/Y', (int) strtotime($al))], $this->linkAzienda($token));
    }

    /** Allo studente che ha invitato l'azienda: la convenzione è stipulata, la tesi può cominciare. */
    /** La convenzione firmata e protocollata, con il file allegato (o, se è troppo grande, il link). @param array{path: string, nome: string}|null $allegato */
    public function stipulataConFile(string $email, string $azienda, string $token, string $protocollo, string $dal, string $al, ?array $allegato): bool
    {
        $d = static fn (string $x): string => $x !== '' ? date('d/m/Y', (int) strtotime($x)) : '';
        $dove = $allegato !== null
            ? 'In allegato trovi la convenzione firmata; la puoi scaricare anche dalla tua pagina personale.'
            : 'Il file è troppo grande per l\'email: scaricalo dalla tua pagina personale, con il pulsante qui sotto.';

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && $this->invio->invia($email, 'tesi_stipulata_file',
            ['azienda' => $azienda, 'protocollo' => $protocollo, 'dal' => $d($dal), 'al' => $d($al), 'dove' => $dove], $this->linkAzienda($token), $allegato !== null ? [$allegato] : []);
    }

    public function stipulataAlloStudente(string $email, string $azienda, string $linkPratica): bool
    {
        return $this->scrivi($email, 'tesi_studente_stipulata', ['azienda' => $this->nomeAzienda($azienda)], $linkPratica);
    }

    /** Al relatore della pratica di tesi collegata: la convenzione dell'azienda è stipulata. Il link porta alla sua area personale, mai alla pratica altrui. */
    public function stipulataAlRelatore(string $email, string $azienda, string $linkArea): bool
    {
        return $this->scrivi($email, 'tesi_relatore_stipulata', ['azienda' => $this->nomeAzienda($azienda)], $linkArea);
    }

    public function promemoria(string $email, string $azienda, string $token, string $stato): bool
    {
        $chiave = match ($stato) {
            Costanti::INVITATA => 'tesi_promemoria_invitata',
            Costanti::RISPOSTA => 'tesi_promemoria_risposta',
            Costanti::RIFIUTATA => 'tesi_promemoria_rifiutata',
            default => 'tesi_promemoria_firma',
        };

        return $this->scrivi($email, $chiave, ['azienda' => $this->nomeAzienda($azienda)], $this->linkAzienda($token));
    }

    public function inScadenza(string $email, string $azienda, string $al, string $linkRichiesta): bool
    {
        return $this->scrivi($email, 'tesi_in_scadenza', ['azienda' => $azienda, 'al' => date('d/m/Y', (int) strtotime($al))], $linkRichiesta);
    }

    // ───────────── All'ufficio e al Direttore ─────────────

    /** @param list<string> $destinatari */
    public function modificheProposte(array $destinatari, string $azienda, int $quanti): int
    {
        return $this->alUfficio($destinatari, 'tesi_modifiche_proposte', ['azienda' => $azienda, 'modifiche' => $quanti . ' modific' . ($quanti === 1 ? 'a' : 'he')]);
    }

    /** @param list<string> $destinatari */
    public function firmataCaricata(array $destinatari, string $azienda, string $firmatario, bool $sostituita, bool $conIter = false): int
    {
        // con la firma in Titulus non si protocolla in entrata: l'avviso dice cosa fare
        return $this->alUfficio($destinatari, $conIter ? 'tesi_firmata_caricata_iter' : 'tesi_firmata_caricata', ['azienda' => $azienda, 'azione' => $sostituita ? 'caricato una nuova versione della' : 'caricato la', 'firmatario_testo' => $firmatario !== '' ? ' (firma di ' . $firmatario . ')' : '']);
    }

    public function firmaRichiesta(string $email, string $nome, string $azienda, string $tokenDirettore, bool $protocollataInEntrata = true): bool
    {
        return $this->scrivi($email, 'tesi_firma_richiesta', ['direttore' => $nome, 'azienda' => $azienda, 'ingresso' => $protocollataInEntrata ? ' e protocollata in entrata' : ''], $this->sito->urlBase() . '/firma_convenzione_tesi.php?t=' . urlencode($tokenDirettore));
    }

    /** @param list<string> $destinatari */
    public function firmataDalDirettore(array $destinatari, string $azienda): int
    {
        return $this->alUfficio($destinatari, 'tesi_firmata_direttore', ['azienda' => $azienda]);
    }

    /** @param list<string> $destinatari @param list<array<string, string|null>> $convenzioni */
    public function scadenzeAllUfficio(array $destinatari, array $convenzioni): int
    {
        $righe = '';
        foreach ($convenzioni as $c) {
            $righe .= '<li><strong>' . $this->h($c['azienda']) . '</strong>: scade il ' . $this->h(date('d/m/Y', (int) strtotime((string) $c['valida_al']))) . '</li>';
        }

        return $this->alUfficio($destinatari, 'tesi_scadenze_ufficio', ['quante' => (string) count($convenzioni), 'elenco' => '<ul>' . $righe . '</ul>']);
    }
}
