<?php

declare(strict_types=1);

namespace App\Portale;

use App\Assistenza\Push\ServizioPush;
use App\Auth\UtenteRepository;
use App\Core\Sito;
use App\Email\DopoEmail;

/**
 * Il punto unico: un'email partita verso l'indirizzo di un account diventa anche una notifica sui dispositivi di quella persona, con l'oggetto come
 * titolo (la categoria, se l'oggetto ha dei nomi) e la frase della categoria come testo (niente dati personali). Dura un giorno. Non parte se il modello è escluso o avvisa già da sé, se l'indirizzo è di
 * nessuno o di più account, o se è stato scritto a mano e mai confermato. La categoria spenta la controlla ServizioPush::avvisaPersona().
 */
final class NotificaDopoEmail implements DopoEmail
{
    public function __construct(private ServizioPush $push, private UtenteRepository $utenti, private Sito $sito)
    {
    }

    public function dopo(string $a, string $chiave, string $oggetto, string $link): void
    {
        $categoria = CategorieAvvisi::gestitaDaSe($chiave) ? null : CategorieAvvisi::di($chiave);
        if ($categoria === null || !$this->push->attivo()) {
            return;
        }
        $account = $this->utenti->conEmail($a);
        if (count($account) !== 1 || UtenteRepository::emailVerificata($account[0]) === null) {
            return;
        }
        $apre = $link !== '' ? $link : $this->sito->urlBase() . '/area_personale.php';
        $this->push->avvisaPersona(
            (int) $account[0]['id'],
            CategorieAvvisi::titolo($chiave, $categoria, $oggetto),
            CategorieAvvisi::CATEGORIE[$categoria]['frase'],
            $apre,
            // con l'impronta del link: due notifiche dello stesso modello su cose diverse non si sostituiscono
            $categoria . '-' . $chiave . '-' . substr(sha1($apre), 0, 8),
            ttl: ServizioPush::UN_GIORNO,
            categoria: $categoria
        );
    }
}
