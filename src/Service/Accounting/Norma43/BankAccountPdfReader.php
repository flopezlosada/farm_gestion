<?php

namespace App\Service\Accounting\Norma43;

/**
 * Lee el «Extracto de operaciones» en PDF de una cuenta de Fiare y lo deja en las mismas
 * piezas que un Norma 43: así el cuadre con el libro, el enganche con los apuntes y las
 * propuestas son los mismos venga el extracto como venga.
 *
 * El PDF trae los movimientos del más antiguo al más nuevo, con el importe y el saldo
 * tras cada uno; el signo va DETRÁS de la cifra («228,09-» es un cargo). Cada página
 * repite en «Saldo Anterior» el saldo con que acaba la anterior: se exige que cada
 * movimiento cuadre con el saldo previo y que cada página empiece donde acabó la
 * anterior, así que si falta o sobra una línea el PDF no vale. La cadena no ve que
 * falte la ÚLTIMA línea de la última página: eso lo coteja el importador con el saldo
 * inicial del extracto siguiente.
 *
 * El IBAN sale enmascarado («ES23 1550 0001 21** **** 6927»), así que la cuenta del
 * libro la elige quien sube el extracto.
 */
class BankAccountPdfReader
{
    /** El título del extracto, para no tomar por cuenta cualquier PDF. */
    private const TITLE = 'EXTRACTO DE OPERACIONES';

    /** «01-11-2026 / 30-11-2026». */
    private const PERIOD_PATTERN = '#(\d{2}-\d{2}-\d{4})\s*/\s*(\d{2}-\d{2}-\d{4})#';

    /** El saldo con que empieza cada página; el signo, si es negativo, va detrás. */
    private const OPENING_PATTERN = '/^Saldo Anterior\s+([\d.]+,\d{2}-?)$/u';

    /** Una línea de movimiento: fecha, oficina, concepto, fecha valor, importe y saldo. */
    private const LINE_PATTERN = '/^(\d{2}-\d{2}-\d{4})\s+\d{4}\s+(.+?)\s+(\d{2}-\d{2})\s+([\d.]+,\d{2}-?)\s+([\d.]+,\d{2}-?)$/u';

    /**
     * Si el texto de un PDF es el extracto de operaciones de una cuenta.
     *
     * @param string $text El texto del PDF.
     */
    public static function looksLikeAccountStatement(string $text): bool
    {
        return str_contains($text, self::TITLE);
    }

    /**
     * Lee el extracto de una sola cuenta sin IBAN utilizable.
     *
     * @param string $text El texto del PDF, una línea por renglón.
     *
     * @throws Norma43Exception Si no es un extracto de operaciones o sus saldos no cuadran.
     */
    public static function fromText(string $text): Norma43File
    {
        if (!self::looksLikeAccountStatement($text)) {
            throw new Norma43Exception('El PDF no es un «Extracto de operaciones» de la cuenta.');
        }
        [$from, $to] = self::period($text);
        $opening = null;
        $balance = null;
        $movements = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $raw) {
            $line = trim($raw);
            if (preg_match(self::OPENING_PATTERN, $line, $m) === 1) {
                $carried = self::cents($m[1]);
                if ($balance !== null && $carried !== $balance) {
                    throw new Norma43Exception(sprintf('Una página empieza con %s y la anterior acabó con %s: falta o sobra algún movimiento. Bájalo otra vez de la banca online.', self::money($carried), self::money($balance)));
                }
                $opening ??= $carried;
                $balance = $carried;
            } elseif (preg_match(self::LINE_PATTERN, $line, $m) === 1) {
                if ($balance === null) {
                    throw new Norma43Exception('No encuentro la línea «Saldo Anterior»: sin ella no se sabe con qué saldo empieza.');
                }
                $after = self::cents($m[5]);
                $amount = $after - $balance;
                if ($amount !== self::cents($m[4])) {
                    throw new Norma43Exception(sprintf('Los saldos no cuadran en «%s»: falta o sobra algún movimiento. Bájalo otra vez de la banca online.', mb_substr($line, 0, 80)));
                }
                $date = self::date($m[1]);
                $movements[] = new Norma43Movement($date, self::valueDate($m[3], $date), '', '', $amount, '', '', '', [trim($m[2])]);
                $balance = $after;
            }
        }
        if ($opening === null || $balance === null) {
            throw new Norma43Exception('No encuentro la línea «Saldo Anterior»: sin ella no se sabe con qué saldo empieza.');
        }

        return new Norma43File([new Norma43Account('', '', '', $from, $to, $opening, $balance, '', $movements)], []);
    }

    /**
     * Primer y último día del periodo.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     *
     * @throws Norma43Exception
     */
    private static function period(string $text): array
    {
        if (preg_match(self::PERIOD_PATTERN, $text, $m) !== 1) {
            throw new Norma43Exception('No encuentro el periodo del extracto en el PDF.');
        }

        return [self::date($m[1]), self::date($m[2])];
    }

    /**
     * Una fecha «dd-mm-aaaa».
     *
     * @throws Norma43Exception
     */
    private static function date(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!d-m-Y', $value);
        if ($date === false || $date->format('d-m-Y') !== $value) {
            throw new Norma43Exception(sprintf('«%s» no es una fecha.', $value));
        }

        return $date;
    }

    /**
     * La fecha valor, que el PDF da sin año («09-11»): el de la fecha del movimiento, o
     * el siguiente si el mes es anterior (movimiento de diciembre con valor de enero).
     *
     * @throws Norma43Exception
     */
    private static function valueDate(string $dayMonth, \DateTimeImmutable $operation): \DateTimeImmutable
    {
        $value = self::date($dayMonth.'-'.$operation->format('Y'));

        return $value < $operation->modify('-6 months') ? $value->modify('+1 year') : $value;
    }

    /** Un importe del PDF con el signo detrás («1.234,56-») en céntimos. */
    private static function cents(string $value): int
    {
        $negative = str_ends_with($value, '-');
        $cents = (int) round((float) str_replace(['.', ',', '-'], ['', '.', ''], $value) * 100);

        return $negative ? -$cents : $cents;
    }

    /** Un saldo en céntimos, para los mensajes: «1.234,56 €». */
    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.').' €';
    }
}
