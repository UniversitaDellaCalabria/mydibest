<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\Sessione;
use App\Core\IndirizzoClient;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Portale\AzioniRapide;
use App\Portale\Pannello\ContestoPannello;
use App\Portale\PulsantiTelefono;

/**
 * Sito pubblico › Pulsanti da telefono (admin/pulsanti_telefono.php): i pulsanti «Cosa vuoi fare?» dell'app Android e della Home del sito sul telefono.
 * Regole in App\Portale\PulsantiTelefono; l'accesso e il token CSRF li ha già controllati il Nucleo. Il disegno è in viste/pannello/pulsanti_telefono.php.
 */
final class PaginaPulsantiTelefono implements Pagina
{
    public function __construct(
        private readonly PulsantiTelefono $pulsanti,
        private readonly AzioniRapide $azioni,
        private readonly ContestoPannello $contesto,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
        private readonly Sessione $sessione,
        private readonly AuditLog $audit,
        private readonly IndirizzoClient $indirizzo,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        $area = $this->contesto->area($r);
        if ($r->eUnPost()) {
            $this->salva($r);

            return Risposta::vai('pulsanti_telefono.php?p_id=' . $area);
        }

        $nuovo = ['chiave' => 'mio_nuovo', 'acceso' => true, 'titolo' => '', 'chi' => array_keys(PulsantiTelefono::GRUPPI), 'link' => '', 'icona' => 'altro'];

        return Risposta::html(Vista::pannello('Pulsanti da telefono', Vista::rendi('pannello/pulsanti_telefono', [
            'campoCsrf' => $this->csrf->campo(),
            'voci' => array_map(self::riga(...), $this->pulsanti->elenco()),
            'nuovo' => self::riga($nuovo),
            'prova' => array_map(fn (string $g, string $nome): array => [
                'nome' => $nome, 'titoli' => array_column($this->azioni->per(null, $g === 'ospite' ? '' : $g), 'titolo'),
            ], array_keys(PulsantiTelefono::GRUPPI), PulsantiTelefono::GRUPPI),
        ])));
    }

    /**
     * Una riga del modulo.
     *
     * @param array{chiave: string, acceso: bool, titolo: string, chi: list<string>, link: string, icona: string} $v
     * @return array<string, mixed>
     */
    private static function riga(array $v): array
    {
        $portale = PulsantiTelefono::PORTALE[$v['chiave']] ?? null;
        $gruppi = PulsantiTelefono::GRUPPI;

        return [
            'chiave' => $v['chiave'], 'acceso' => (int) $v['acceso'], 'titolo' => $v['titolo'], 'link' => $v['link'],
            'aggiunto' => (int) ($portale === null),
            'nome' => $portale[0] ?? '',
            'nota' => $portale[2] ?? '',
            'gruppi' => $portale !== null && $portale[1] === null ? [] : array_map(static fn (string $g, string $nome): array => [
                'chiave' => $g, 'nome' => $nome, 'scelto' => (int) in_array($g, $v['chi'], true),
            ], array_keys($gruppi), $gruppi),
            'icone' => array_map(static fn (string $i, array $x): array => [
                'chiave' => $i, 'nome' => $x[0], 'scelta' => (int) ($i === $v['icona']),
            ], array_keys(PulsantiTelefono::ICONE), PulsantiTelefono::ICONE),
        ];
    }

    private function salva(Richiesta $r): void
    {
        $dati = $r->datiModulo();
        if (isset($dati['ripristina'])) {
            $this->pulsanti->ripristina();
            $this->registra('Pulsanti da telefono: tornati a quelli di partenza');
            $this->flash->imposta('I pulsanti sono tornati quelli di partenza.');

            return;
        }
        $voci = array_values(array_filter(is_array($dati['voci'] ?? null) ? $dati['voci'] : [], 'is_array'));
        $errori = [];
        $aggiunti = 0;
        foreach ($voci as $v) {
            if (!is_string($v['chiave'] ?? null) || !PulsantiTelefono::aggiunto($v['chiave'])) {
                continue;
            }
            ++$aggiunti;
            $errori[] = PulsantiTelefono::errore(is_string($v['titolo'] ?? null) ? $v['titolo'] : '', is_string($v['link'] ?? null) ? $v['link'] : '');
        }
        if ($aggiunti > PulsantiTelefono::MAX_AGGIUNTI) {
            $errori[] = 'Puoi aggiungere al massimo ' . PulsantiTelefono::MAX_AGGIUNTI . ' pulsanti.';
        }
        if ($voci === []) {
            $errori[] = 'Non è arrivato nessun pulsante.';
        }
        $errori = array_unique(array_filter($errori));
        if ($errori !== []) {
            // niente a metà: con un pulsante sbagliato non si salva nessuna modifica
            $this->flash->imposta(implode(' ', $errori) . ' Non ho salvato niente.', 'danger');

            return;
        }
        $this->pulsanti->salva($voci);
        $this->registra('Pulsanti da telefono modificati');
        $this->flash->imposta('Pulsanti salvati: valgono subito per il sito da telefono e per l\'app.');
    }

    private function registra(string $azione): void
    {
        $uid = (int) $this->sessione->leggi('utente_id');
        if ($uid > 0) {
            $this->audit->registra($uid, $azione, [], $this->indirizzo->ip() ?? 'Sconosciuto');
        }
    }
}
