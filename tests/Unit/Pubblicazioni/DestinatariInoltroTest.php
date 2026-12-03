<?php

declare(strict_types=1);

namespace Tests\Unit\Pubblicazioni;

use App\Pubblicazioni\ApprovazionePubblicazioni;
use App\Pubblicazioni\NotifichePubblicazioni;
use PHPUnit\Framework\TestCase;

/**
 * L'inoltro agli operatori, senza database: quando c'è il passaggio (statoDopoApprovazione), chi riceve un'email dopo «Inoltra agli operatori»
 * (NotifichePubblicazioni::destinatariInoltro) e chi la riceve dopo un'approvazione che va ancora inoltrata (destinatariDecisione con «inoltro»).
 */
final class DestinatariInoltroTest extends TestCase
{
    /** @return array{persona_id: string, nome: string, email: string} */
    private static function persona(string $id, string $email): array
    {
        return ['persona_id' => $id, 'nome' => $id, 'email' => $email];
    }

    /** @param list<array{gruppo: string, email: string, nome: string}> $d @return array<string, string> indirizzo => gruppo */
    private static function mappa(array $d): array
    {
        return array_column($d, 'gruppo', 'email');
    }

    public function testIlPassaggioCEsoloSeQualcunoPuoInoltrare(): void
    {
        self::assertSame('ricevuta', ApprovazionePubblicazioni::statoDopoApprovazione(0), 'lista vuota o senza account: subito agli operatori, come prima');
        self::assertSame('da_inoltrare', ApprovazionePubblicazioni::statoDopoApprovazione(1));
        self::assertSame('da_inoltrare', ApprovazionePubblicazioni::statoDopoApprovazione(3));
    }

    public function testDopoLInoltroVaSoloAChiLavoraEAChiEInformato(): void
    {
        $d = NotifichePubblicazioni::destinatariInoltro([
            'ufficio' => [self::persona('P-UFF', 'silvana@unical.it'), self::persona('P-FLO', 'floriana@unical.it')],
            'conoscenza' => [self::persona('P-CON', 'anna@unical.it')],
            // le altre liste non contano, anche se chi chiama le passa
            'inoltro' => [self::persona('P-INO', 'ines@unical.it')],
            'richiedente' => [self::persona('P-DOC', 'maria.rossi@unical.it')],
            'approvatore' => [self::persona('P-DIR', 'dario@unical.it')],
        ]);

        self::assertSame(['silvana@unical.it' => 'ufficio', 'floriana@unical.it' => 'ufficio', 'anna@unical.it' => 'conoscenza'], self::mappa($d));
    }

    public function testDopoLInoltroOgnunoUnaVoltaSolaEPrimaComeChiLavora(): void
    {
        $d = NotifichePubblicazioni::destinatariInoltro([
            'conoscenza' => [
                self::persona('P-UFF', 'silvana.privata@unical.it'),   // la stessa persona con un altro indirizzo
                ['email' => 'Gianni@Unical.it'],                        // lo stesso indirizzo scritto diverso
                self::persona('P-CON', 'anna@unical.it'),
                self::persona('P-VUO', ''),
                ['persona_id' => 'P-ERR', 'email' => 'non un indirizzo'],
            ],
            'ufficio' => [self::persona('P-UFF', 'silvana@unical.it'), self::persona('P-GIA', 'gianni@unical.it')],
        ]);

        self::assertSame(['silvana@unical.it' => 'ufficio', 'gianni@unical.it' => 'ufficio', 'anna@unical.it' => 'conoscenza'], self::mappa($d));
        self::assertCount(3, $d, 'nessuna riga in più');
        self::assertSame([], NotifichePubblicazioni::destinatariInoltro([]));
    }

    public function testApprovataDaInoltrareVaAChiInoltraAChiHaInviatoEAgliAltriApprovatori(): void
    {
        $liste = [
            'inoltro' => [self::persona('P-FLO', 'floriana@unical.it')],
            'richiedente' => [self::persona('P-DOC', 'maria.rossi@unical.it')],
            // Floriana è anche tra chi approva: riceve una sola email, quella che le chiede di inoltrare
            'approvatore' => [self::persona('P-DIR', 'dario@unical.it'), self::persona('P-FLO', 'floriana@unical.it'), self::persona('P-VIC', 'vice@unical.it')],
        ];

        self::assertSame(
            ['floriana@unical.it' => 'inoltro', 'maria.rossi@unical.it' => 'richiedente', 'vice@unical.it' => 'approvatore'],
            self::mappa(NotifichePubblicazioni::destinatariDecisione(true, $liste, 'P-DIR'))
        );
        // respinta: «inoltro» non conta
        self::assertArrayNotHasKey('inoltro', array_flip(self::mappa(NotifichePubblicazioni::destinatariDecisione(false, $liste, 'P-DIR'))));
    }
}
