<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Anagrafi\ServizioPersone;
use App\Core\Container;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Sito;
use App\Infrastructure\Sicurezza\Cifratura;
use App\Infrastructure\Storage\Upload;
use App\Protocollo\ProtocolloRepository;
use App\Protocollo\SeguitiIter;
use App\Protocollo\SeguitoIter;
use App\Sistema\FileEnv;
use Throwable;

/** Servizi del modulo Tutorato nel container (scoperta da App\Core\App). */
final class Registrazione
{
    public static function registra(Container $c): void
    {
        // Il .env letto una sola volta (INCARICHI_SOLO_SPID_CIE, FIRME_GIORNI_SOLLECITO): come env_valore()
        $c->set(FileEnv::class, static fn (): FileEnv => new FileEnv(defined('FILE_ENV') ? (string) FILE_ENV : (defined('RADICE_SITO') ? (string) RADICE_SITO : dirname(__DIR__, 2)) . '/.env'));
        // Cifratura dei dati bancari della dichiarazione individuale: chiave CIFRATURA_CHIAVE del .env
        $c->set(Cifratura::class, static fn (Container $c): Cifratura => Cifratura::daEnv($c->get(FileEnv::class)));
        // Decreti e UNILAV (PDF caricati a mano): stessa cartella dei PDF delle lettere
        $c->set(FileTutorato::class, static fn (Container $c): FileTutorato => new FileTutorato(
            $c->get(BandoRepository::class),
            $c->get(IncaricoRepository::class),
            $c->get(Upload::class),
            $c->get(Sito::class),
            defined('DIR_INCARICHI') ? (string) DIR_INCARICHI : Costanti::DIR_INCARICHI
        ));
        // Cartella dei PDF: DIR_INCARICHI se è stata ridefinita (le prove automatiche scrivono in cache/prove/)
        $c->set(ArchivioIncarichi::class, static fn (Container $c): ArchivioIncarichi => new ArchivioIncarichi(
            $c->get(IncaricoRepository::class),
            $c->get(Upload::class),
            $c->get(Sito::class),
            defined('DIR_INCARICHI') ? (string) DIR_INCARICHI : Costanti::DIR_INCARICHI
        ));
        // Con la regola «tutorato_lettera» in azione «iter» la lettera firmata dal docente va a Titulus invece che al Direttore nel portale. Il collegamento si
        // risolve solo al momento della firma (AvvioIterLettera usa a sua volta ServizioIncarichi); senza modulo Protocollo non cambia niente.
        $c->set(ServizioIncarichi::class, static fn (Container $c): ServizioIncarichi => (new ServizioIncarichi(
            $c->get(IncaricoRepository::class), $c->get(BandoRepository::class), $c->get(DatiLettera::class), $c->get(DocumentiIncarico::class), $c->get(ArchivioIncarichi::class),
            $c->get(NotificheIncarichi::class), $c->get(ServizioDichiarazione::class), $c->get(VerificaPdfFirmato::class), $c->get(ServizioPersone::class), $c->get(Sito::class),
            $c->get(Orologio::class), $c->get(IndirizzoClient::class), $c->get(FileEnv::class)
        ))->conIter(
            static function () use ($c): bool {
                try {
                    return AvvioIterLettera::regolaInIter($c->get(ProtocolloRepository::class));
                } catch (Throwable) {
                    return false;
                }
            },
            static fn (int $id): ?string => $c->get(AvvioIterLettera::class)->dopoFirmaDocente($id)
        ));
        // Iter «approva e firma»: cosa succede alla lettera quando Titulus rifiuta, conclude o respinge
        $c->set(SeguitiIter::chiave(ProtocollaLetteraInTitulus::RIF), static fn (Container $c): SeguitoIter => $c->get(SeguitoLettera::class));
    }
}
