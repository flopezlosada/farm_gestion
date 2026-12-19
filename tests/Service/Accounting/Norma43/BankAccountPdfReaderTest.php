<?php

namespace App\Tests\Service\Accounting\Norma43;

use App\Service\Accounting\Norma43\BankAccountPdfReader;
use App\Service\Accounting\Norma43\Norma43Account;
use App\Service\Accounting\Norma43\Norma43Exception;
use PHPUnit\Framework\TestCase;

/**
 * Lectura del texto del «Extracto de operaciones» de una cuenta de Fiare (sintético:
 * titular, cuentas y cifras inventados, con la disposición del texto que saca el lector
 * de PDF del extracto real).
 */
class BankAccountPdfReaderTest extends TestCase
{
    /** Cabecera de página, con el IBAN enmascarado como lo pone el banco. */
    private const HEAD = <<<'TXT'
EXTRACTO DE OPERACIONES
01-03-2091 / 31-03-2091
OFICINA TELÉFONO FECHA
Titulares de la Cuenta NÚMERO DE CUENTA (IBAN) BIC:
ASOC INVENTADA	ES99 9999 0001 11** **** 1234	XXXXES21
Fecha Oficina Concepto	F.Valor Importe (EUR) Saldo (EUR)
TXT;

    /**
     * Cargos con el signo detrás, abonos sin él, miles con punto, saldos que cuadran
     * entre dos páginas y fecha valor posterior. La cuenta queda por elegir (IBAN enmascarado).
     */
    public function testMovimientosConElSignoDetrasYDosPaginas(): void
    {
        $text = self::HEAD."\n"
            ."                      Saldo Anterior                                                    2.771,16\n"
            ."  02-03-2091   0001   TRF. PERSONA UNO  02-03               43,50             2.814,66\n"
            ."  05-03-2091   0003   TARJETA TJ MIXTA PERSON  05-03              228,09-            2.586,57\n"
            ."  10-03-2091   0101   AB.REM.20910022352  12-03            7.308,80             9.895,37\n"
            ."pie de la página 1\n".self::HEAD."\n"
            ."                      Saldo Anterior                                                    9.895,37\n"
            ."  28-03-2091   0101   RCBO.TGSS. COTIZACION  30-03            10.000,00-            104,63-\n"
            ."  31-03-2091   0001   TRF. PERSONA DOS  02-04               25,00-            129,63-\n";

        $file = BankAccountPdfReader::fromText($text);

        $this->assertSame([], $file->warnings);
        $account = $file->accounts[0];
        $this->assertSame(Norma43Account::UNKNOWN_KEY, $account->key());
        $this->assertSame('2091-03-01', $account->from->format('Y-m-d'));
        $this->assertSame('2091-03-31', $account->to->format('Y-m-d'));
        $this->assertSame(277116, $account->openingCents);
        $this->assertSame(-12963, $account->closingCents);
        $this->assertSame([4350, -22809, 730880, -1000000, -2500], array_map(static fn ($m): int => $m->amountCents, $account->movements));
        $this->assertSame('2091-03-10', $account->movements[2]->operationDate->format('Y-m-d'));
        $this->assertSame('2091-03-12', $account->movements[2]->valueDate->format('Y-m-d'));
        $this->assertSame(['AB.REM.20910022352'], $account->movements[2]->texts);
    }

    /** Un movimiento de diciembre con valor de enero lleva el año siguiente. */
    public function testFechaValorDeEneroEnUnMovimientoDeDiciembre(): void
    {
        $text = str_replace(['01-03-2091 / 31-03-2091'], ['01-12-2091 / 31-12-2091'], self::HEAD)."\n"
            ."  Saldo Anterior   100,00\n"
            ."  31-12-2091   0001   TRF. PERSONA UNO  02-01   50,00   150,00\n";

        $movement = BankAccountPdfReader::fromText($text)->accounts[0]->movements[0];

        $this->assertSame('2092-01-02', $movement->valueDate->format('Y-m-d'));
    }

    /** Una página que no empieza donde acabó la anterior: falta o sobra una línea. */
    public function testPaginaQueNoEnlazaSeRechaza(): void
    {
        $text = self::HEAD."\n  Saldo Anterior   100,00\n  02-03-2091   0001   TRF. UNO  02-03   50,00   150,00\n"
            .self::HEAD."\n  Saldo Anterior   175,00\n  03-03-2091   0001   TRF. DOS  03-03   5,00   180,00\n";

        $this->expectException(Norma43Exception::class);
        $this->expectExceptionMessage('Una página empieza con 175,00 € y la anterior acabó con 150,00 €');
        BankAccountPdfReader::fromText($text);
    }

    /** Un saldo que no es el anterior más el importe: falta o sobra un movimiento. */
    public function testSaldoQueNoCuadraSeRechaza(): void
    {
        $text = self::HEAD."\n  Saldo Anterior   100,00\n  02-03-2091   0001   TRF. UNO  02-03   50,00   160,00\n";

        $this->expectException(Norma43Exception::class);
        $this->expectExceptionMessage('Los saldos no cuadran en «02-03-2091');
        BankAccountPdfReader::fromText($text);
    }

    /** Sin «Saldo Anterior» no se sabe con qué saldo empieza. */
    public function testSinSaldoAnteriorSeRechaza(): void
    {
        $this->expectException(Norma43Exception::class);
        $this->expectExceptionMessage('No encuentro la línea «Saldo Anterior»');
        BankAccountPdfReader::fromText(self::HEAD."\n  02-03-2091   0001   TRF. UNO  02-03   50,00   150,00\n");
    }

    /** Otro PDF (la liquidación de la tarjeta, una factura) no es este extracto. */
    public function testOtroPdfNoSeReconoce(): void
    {
        $this->assertFalse(BankAccountPdfReader::looksLikeAccountStatement('Extracto liquidación de TARJETA DE CRÉDITO'));
        $this->expectException(Norma43Exception::class);
        BankAccountPdfReader::fromText('Factura 123');
    }
}
