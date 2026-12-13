<?php

namespace App\Tests\Service\Accounting\Norma43;

/**
 * El texto que saca el lector de PDF del «Extracto liquidación de tarjeta de crédito»
 * de Fiare, con su misma disposición (tabuladores en la cabecera, columnas separadas
 * por varios blancos) y datos inventados.
 */
final class CardPdfText
{
    /**
     * @param string                                                     $from    «dd-mm-aaaa».
     * @param string                                                     $to      «dd-mm-aaaa».
     * @param string                                                     $opening Saldo dispuesto anterior, «1.234,56».
     * @param list<array{string, string, string, string, string, string}> $lines   Fecha, concepto, lugar, referencia, importe y saldo tras él.
     */
    public static function statement(string $from, string $to, string $opening, array $lines, ?string $charges = null, ?string $credits = null): string
    {
        $charges ??= self::sum($lines, $opening, true);
        $credits ??= self::sum($lines, $opening, false);
        $rows = array_map(
            static fn (array $l): string => sprintf('%s %-40s %-26s %-14s %10s %24s', $l[0], $l[1], $l[2], $l[3], $l[4], $l[5]),
            $lines,
        );
        $openingDate = str_replace('-', '/', $from);

        return implode("\n", [
            "TITULAR\tPERSONA INVENTADA\tPeriodo de Liquidación{$from} AL {$to} Fecha de Pago05-11-2091",
            "NÚMERO DE TARJETA 000000******0000\tLímite de Crédito 1.000,00\tForma de Pago CONTADO",
            'NÚMERO DE CUENTA (IBAN) ES00 9999 ********* ****0000',
            'DETALLE DE MOVIMIENTOS DEL PERÍODO DE LIQUIDACIÓN (EUR)',
            "F. Operación\tConcepto\tLocalización \tReferencia Cargos Abonos",
            'Saldo Dispuesto',
            'Acumulado',
            sprintf('%s SALDO DISPUESTO LIQUIDACIÓN ANTERIOR %80s', $openingDate, $opening),
            ...$rows,
            '9999 00000 A002 01   0000001 01/01 20911028 OO F-AAB-1A 00',
            'EXTRACTO LIQUIDACIÓN',
            'DE TARJETA DE CRÉDITO ',
            '',
            'DETALLE DE LIQUIDACIÓN (EUR)',
            'IMPORTE TOTAL A PAGAR (2)',
            '05-11-2091',
            "    {$opening}",
            '+',
            "GASTOS    {$charges}-",
            "RECIBO ANTERIOR    {$credits}= ",
        ]);
    }

    /**
     * Lo cargado (o abonado) en el periodo, según suba (o baje) el saldo de cada línea.
     *
     * @param list<array{string, string, string, string, string, string}> $lines
     */
    private static function sum(array $lines, string $opening, bool $charges): string
    {
        $cents = static fn (string $v): int => (int) round((float) str_replace(['.', ','], ['', '.'], $v) * 100);
        $before = $cents($opening);
        $total = 0;
        foreach ($lines as $l) {
            $after = $cents($l[5]);
            if (($after > $before) === $charges) {
                $total += $cents($l[4]);
            }
            $before = $after;
        }

        return number_format($total / 100, 2, ',', '.');
    }
}
