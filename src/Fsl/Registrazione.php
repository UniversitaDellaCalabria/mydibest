<?php

declare(strict_types=1);

namespace App\Fsl;

use App\Attestati\RegoleClasse as RegoleClasseAttestati;
use App\Core\Ambiente;
use App\Core\Container;
use App\Core\Database;
use App\Core\Sito;
use App\Anagrafi\ServizioScuole;
use App\Email\InvioEmail;
use App\Infrastructure\Mail\ImpaginatoreEmail;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Mail\SmtpMailer;
use App\Protocollo\ProtocolloRepository;
use App\Protocollo\SeguitiIter;
use App\Sistema\FileEnv;
use App\Infrastructure\Storage\Upload;
use App\Tutorato\VerificaPdfFirmato;
use App\Uffici\Direzione;
use App\Infrastructure\Pdf\FirmePades;
use App\Infrastructure\Pdf\VerificaFirme;
use App\Iscritti\Convenzioni;
use App\Iscrizioni\RegoleFsl;

/** Servizi del modulo FSL nel container (scoperta da App\Core\App). */
final class Registrazione
{
    public static function registra(Container $c): void
    {
        // Le regole e le convenzioni della FSL, usate dai moduli Attestati, Iscrizioni e Iscritti
        $c->set(RegoleClasseAttestati::class, static fn (Container $c): RegoleClasseAttestati => $c->get(RegoleClasse::class));
        $c->set(RegoleFsl::class, static fn (Container $c): RegoleFsl => $c->get(RegoleIscrizioniFsl::class));
        $c->set(Convenzioni::class, static fn (Container $c): Convenzioni => $c->get(ConvenzioniIscritti::class));
        // La firma del Direttore: dopo ogni firma registrata può partire il protocollo automatico (risolto solo a firma fatta: se Titulus non è configurato non succede niente)
        $c->set(ServizioFirmaDirettore::class, static fn (Container $c): ServizioFirmaDirettore => (new ServizioFirmaDirettore(
            $c->get(ConvenzioneCompilataRepository::class), $c->get(Direzione::class), $c->get(NotificheConvenzioni::class),
            $c->get(VerificaPdfFirmato::class), $c->get(Upload::class), $c->get(Sito::class)
        ))->conDopoFirma(static fn (int $id): ?string => $c->get(ProtocolloAutomaticoConvenzioneFsl::class)->dopoFirma($id)));
        // Convenzioni passate dall'iter «approva e firma»: dopo la registrazione partono l'avviso ai docenti e la PEC alla scuola
        $c->set(ServizioConvenzioneFirmata::class, static fn (Container $c): ServizioConvenzioneFirmata => (new ServizioConvenzioneFirmata(
            $c->get(ConvenzioneCompilataRepository::class), $c->get(ServizioConvenzioni::class), $c->get(NotificheConvenzioni::class), $c->get(ServizioFirmaDirettore::class),
            $c->get(VerificaFirme::class), $c->get(Upload::class), $c->get(Sito::class), $c->get(ProtocolloRepository::class)
        ))->conDopoRegistrazione(static function (int $id) use ($c): void {
            if (!empty($c->get(ConvenzioneCompilataRepository::class)->perId($id)['iter_il'])) {
                $c->get(SeguitoFsl::class)->dopoRegistrazione($id);
            }
        }));
        // Il seguito dell'iter di Titulus per le convenzioni FSL
        $c->set(SeguitiIter::chiave(ProtocollaDefinitivaFslInTitulus::RIF), static fn (Container $c): SeguitoFsl => $c->get(SeguitoFsl::class));
        // La PEC alla scuola: con il server del .env (PEC_SMTP_*), senza ripiegare su mail()
        $c->set(PecScuola::class, static fn (Container $c): PecScuola => new PecScuola(
            $c->get(Database::class), $c->get(ServizioScuole::class), $c->get(ConvenzioneCompilataRepository::class), $c->get(ServizioConvenzioneFirmata::class),
            $c->get(FileEnv::class), $c->get(InvioEmail::class),
            static fn (array $server): Mailer => new SmtpMailer($c->get(Database::class), $c->get(ImpaginatoreEmail::class),
                defined('AMBIENTE_LOCALE') && AMBIENTE_LOCALE ? $c->get(Sito::class)->radice() . '/cache/email_locali/' : null, Ambiente::corrente(), $server)
        ));
        // La verifica delle firme PAdES dei PDF
        $c->set(VerificaFirme::class, static fn (): VerificaFirme => new FirmePades());
    }
}
