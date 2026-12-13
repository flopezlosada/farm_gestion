<?php

namespace App\Tests\Service\Accounting\Norma43;

use App\Service\Accounting\Norma43\CardStatementPdfReader;
use App\Service\Accounting\Norma43\Norma43Account;
use App\Service\Accounting\Norma43\Norma43Exception;
use PHPUnit\Framework\TestCase;

/**
 * Lectura del texto del «Extracto liquidación de tarjeta de crédito» de Fiare
 * (sintético: titular, tarjeta, comercios y cifras inventados, con la disposición del
 * texto que saca el lector de PDF del extracto real).
 */
class CardStatementPdfReaderTest extends TestCase
{
    /**
     * Compras negativas, el recibo de la liquidación anterior positivo y los saldos con
     * el signo del libro: lo dispuesto se debe. La cuenta queda por elegir (sin IBAN).
     */
    public function testComprasYReciboConElSignoDelLibro(): void
    {
        $file = CardStatementPdfReader::fromText(CardPdfText::statement('27-09-2091', '27-10-2091', '246,90', [
            ['29/09/2091', 'FERRETERIA INVENTADA', 'PUEBLO UNO', '09900002', '145,20', '392,10'],
            ['04/10/2091', 'RECIBO LIQUIDACIÓN ANTERIOR', '', '09900003', '246,90', '145,20'],
            ['19/10/2091', 'TIENDA ONLINE INVENTADA', 'PUEBLO DOS', '09900004', '82,89', '228,09'],
        ]));

        $this->assertSame([], $file->warnings);
        $this->assertCount(1, $file->accounts);
        $account = $file->accounts[0];
        $this->assertSame(Norma43Account::UNKNOWN_KEY, $account->key(), 'el IBAN del PDF es del banco que liquida, no de la tarjeta');
        $this->assertSame('2091-09-28', $account->from->format('Y-m-d'), 'el saldo anterior es el del cierre del día de corte');
        $this->assertSame('2091-10-27', $account->to->format('Y-m-d'));
        $this->assertSame(-24690, $account->openingCents);
        $this->assertSame(-22809, $account->closingCents);
        $this->assertSame([-14520, 24690, -8289], array_map(static fn ($m): int => $m->amountCents, $account->movements));
        $purchase = $account->movements[0];
        $this->assertSame('2091-09-29', $purchase->operationDate->format('Y-m-d'));
        $this->assertSame('2091-09-29', $purchase->valueDate->format('Y-m-d'));
        $this->assertSame('09900002', $purchase->document);
        $this->assertSame(['FERRETERIA INVENTADA', 'PUEBLO UNO'], $purchase->texts, 'el concepto primero: es el que se propone al anotar');
        $this->assertSame(['RECIBO LIQUIDACIÓN ANTERIOR'], $account->movements[1]->texts);
    }

    /** Importes con miles y un periodo sin movimientos (sólo el saldo anterior). */
    public function testMilesYPeriodoSinMovimientos(): void
    {
        $withThousands = CardStatementPdfReader::fromText(CardPdfText::statement('27-09-2091', '27-10-2091', '0,00', [
            ['01/10/2091', 'PROVEEDOR GRANDE', 'PUEBLO', '09900001', '1.234,56', '1.234,56'],
        ]))->accounts[0];
        $this->assertSame(-123456, $withThousands->movements[0]->amountCents);
        $this->assertSame(-123456, $withThousands->closingCents);

        $empty = CardStatementPdfReader::fromText(CardPdfText::statement('27-09-2091', '27-10-2091', '50,00', []))->accounts[0];
        $this->assertSame([], $empty->movements);
        $this->assertSame(-5000, $empty->openingCents);
        $this->assertSame(-5000, $empty->closingCents);
    }

    /** Una devolución del comercio baja lo dispuesto: entra en la tarjeta. */
    public function testUnaDevolucionEntra(): void
    {
        $account = CardStatementPdfReader::fromText(CardPdfText::statement('27-09-2091', '27-10-2091', '100,00', [
            ['02/10/2091', 'DEVOLUCION COMERCIO', 'PUEBLO', '09900001', '30,00', '70,00'],
        ]))->accounts[0];

        $this->assertSame(3000, $account->movements[0]->amountCents);
        $this->assertSame(-7000, $account->closingCents);
    }

    /** Si el saldo no sube ni baja en el importe, falta o sobra una línea: no vale. */
    public function testSaldosQueNoCuadranSeRechazan(): void
    {
        $this->expectException(Norma43Exception::class);
        $this->expectExceptionMessage('Los saldos no cuadran');

        CardStatementPdfReader::fromText(CardPdfText::statement('27-09-2091', '27-10-2091', '100,00', [
            ['02/10/2091', 'COMPRA', 'PUEBLO', '09900001', '30,00', '135,00'],
        ]));
    }

    /**
     * Si falta la última línea, la cadena de saldos no lo ve: lo ve el resumen. Aquí el
     * resumen cuenta dos compras y la tabla sólo trae una.
     */
    public function testSiFaltaLaUltimaLineaElResumenNoCuadra(): void
    {
        $this->expectException(Norma43Exception::class);
        $this->expectExceptionMessage('el resumen del PDF dice 150,00 €');

        CardStatementPdfReader::fromText(CardPdfText::statement('27-09-2091', '27-10-2091', '100,00', [
            ['02/10/2091', 'COMPRA', 'PUEBLO', '09900001', '30,00', '130,00'],
        ], '50,00', '0,00'));
    }

    /** Un fichero que empieza como PDF pero está roto: error claro, no un fallo de la página. */
    public function testUnPdfRotoDaUnErrorClaro(): void
    {
        $this->expectException(Norma43Exception::class);
        $this->expectExceptionMessage('No se puede leer el PDF');

        (new CardStatementPdfReader())->read("%PDF-1.4\nesto no es un pdf\n");
    }

    /** Otro PDF (una factura, el extracto de la cuenta) no se toma por el de la tarjeta. */
    public function testOtroPdfSeRechaza(): void
    {
        $this->expectException(Norma43Exception::class);
        $this->expectExceptionMessage('no es un «Extracto liquidación de tarjeta de crédito»');

        CardStatementPdfReader::fromText("FACTURA\n01/10/2091 ALGO   12,00   12,00\n");
    }

    /** Sin la línea del saldo anterior no se sabe con qué saldo empieza. */
    public function testSinSaldoAnteriorSeRechaza(): void
    {
        $text = str_replace('SALDO DISPUESTO LIQUIDACIÓN ANTERIOR', 'OTRA COSA', CardPdfText::statement('27-09-2091', '27-10-2091', '0,00', []));

        $this->expectException(Norma43Exception::class);
        $this->expectExceptionMessage('SALDO DISPUESTO LIQUIDACIÓN ANTERIOR');

        CardStatementPdfReader::fromText($text);
    }

    /** Sólo la firma decide que es un PDF, no el nombre del fichero. */
    public function testReconoceUnPdfPorSuFirma(): void
    {
        $this->assertTrue(CardStatementPdfReader::looksLikePdf("%PDF-1.4\n..."));
        $this->assertFalse(CardStatementPdfReader::looksLikePdf("1199990001...\n"));
    }
}
