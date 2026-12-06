<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Core\Sito;
use App\Infrastructure\Storage\Upload;
use App\Risorse\AllegatiRichieste;

/**
 * Base delle prove del passo R4a (richieste ai laboratori a campioni): la base di «Gestisci la risorsa» (due aree, tre risorse, sei persone, Container
 * vero con sessione, posta e orologio finti) più una settima persona, Maria, che chiede; il Microscopio diventa «a richiesta» (referente: Rita, gestore
 * dell'area: Gino, amministratore: Ada), il Laser resta a orario. I file allegati finiscono in una radice temporanea (mai nella cartella vera del sito) e
 * si accettano anche se non arrivano da un modulo web. «Oggi» = 05/12/2026, ore 09:00.
 */
abstract class RichiesteBase extends GestisciRisorsaBase
{
    protected const MARIA = 7;

    protected string $radiceFile = '';

    protected function tabelle(): array
    {
        return parent::tabelle() + [
            'richieste_risorse' => self::tabellaVera('richieste_risorse'),
            'richieste_risorse_messaggi' => self::tabellaVera('richieste_risorse_messaggi'),
            'rate_limit_attempts' => self::tabellaVera('rate_limit_attempts'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id, ruoli_secondari) VALUES (7, 'Maria', 'Richiedente', 'maria@x.it', 5, '')");
        $this->db->esegui("UPDATE risorse SET modalita = 'richiesta' WHERE id = ?", [$this->ris['Microscopio']]);

        $this->radiceFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'richieste_' . bin2hex(random_bytes(4));
        mkdir($this->radiceFile, 0777, true);
        $sito = new Sito($this->radiceFile, 'https://portale.test/eventi');
        $this->c->istanza(Sito::class, $sito);
        $this->c->istanza(AllegatiRichieste::class, new AllegatiRichieste($this->c->get(Upload::class), $sito, false));
    }

    protected function tearDown(): void
    {
        self::togliCartella($this->radiceFile);
        parent::tearDown();
    }

    protected static function togliCartella(string $cartella): void
    {
        if ($cartella === '' || !is_dir($cartella)) {
            return;
        }
        foreach (scandir($cartella) ?: [] as $voce) {
            if ($voce === '.' || $voce === '..') {
                continue;
            }
            $p = $cartella . DIRECTORY_SEPARATOR . $voce;
            is_dir($p) ? self::togliCartella($p) : @unlink($p);
        }
        @rmdir($cartella);
    }

    /** Un file come lo darebbe $_FILES: un PDF vero (o un contenuto a scelta) in un file temporaneo. @return array<string, mixed> */
    protected function file(string $nome = 'campioni.pdf', ?string $contenuto = null): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rq');
        file_put_contents($tmp, $contenuto ?? "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

        return ['name' => $nome, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($tmp)];
    }

    /** @return list<string> destinatari delle email partite finora */
    protected function destinatari(): array
    {
        return array_column($this->mailer->inviate, 'a');
    }

    /** Quante email sono partite per quel destinatario con quell'oggetto (anche in parte). */
    protected function quante(string $a, string $oggetto): int
    {
        return count(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a && str_contains($m['oggetto'], $oggetto)));
    }
}
