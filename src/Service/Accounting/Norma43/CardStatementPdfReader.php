<?php

namespace App\Service\Accounting\Norma43;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * Lee el «Extracto liquidación de tarjeta de crédito» en PDF que da Fiare (lo único que
 * deja bajar de la tarjeta) y lo deja en las mismas piezas que un Norma 43: así las
 * compras entran en la cuenta de la tarjeta con el mismo cruce y las mismas
 * propuestas que un extracto del banco.
 *
 * Signos como en el libro, donde la tarjeta es una cuenta más: una compra (cargo) sale,
 * negativa; el recibo con que el banco la liquida (abono) entra, positivo, y es la
 * mitad del traspaso que ya anota {@see CardSettlementBooker}. El saldo es el «saldo
 * dispuesto» con el signo cambiado: lo gastado y aún no liquidado se debe.
 *
 * El texto del PDF no dice en qué columna va un importe, si en Cargos o en Abonos: lo
 * dice la cadena de saldos. Si el saldo dispuesto sube en el importe, es un cargo; si
 * baja, un abono. Si no cuadra de ninguna de las dos maneras, falta o sobra una línea y
 * el PDF no vale. La cadena no ve que falte la ÚLTIMA línea: para eso el saldo final se
 * compara con el resumen de la liquidación (anterior + GASTOS − RECIBO ANTERIOR).
 *
 * El periodo va «del 27 al 27»: el saldo anterior es el del cierre del día de corte, así
 * que el extracto empieza el día siguiente. Así los de meses seguidos no se solapan y el
 * importador compara el saldo inicial de uno con el final del anterior.
 */
class CardStatementPdfReader
{
    /** Marca del contenedor PDF. */
    private const SIGNATURE = '%PDF-';

    /** El título del extracto, para no tomar por tarjeta cualquier PDF. */
    private const TITLE = 'TARJETA DE CRÉDITO';

    /** Primera línea de la tabla: el saldo con que empieza el periodo. */
    private const OPENING = 'SALDO DISPUESTO LIQUIDACIÓN ANTERIOR';

    /** «Periodo de Liquidación 27-09-2026 AL 27-10-2026», con o sin blancos. */
    private const PERIOD_PATTERN = '/Periodo de Liquidaci[óo]n\s*(\d{2}-\d{2}-\d{4})\s*AL\s*(\d{2}-\d{2}-\d{4})/u';

    /** Una línea de movimiento: fecha, textos y uno o dos importes al final (importe y saldo). */
    private const LINE_PATTERN = '/^(\d{2}\/\d{2}\/\d{4})\s+(.*?)\s+(-?[\d.]+,\d{2})(?:\s+(-?[\d.]+,\d{2}))?\s*$/u';

    /** En el resumen: lo cargado en el periodo y lo abonado. */
    private const SUMMARY_PATTERNS = [
        'charges' => '/GASTOS\s+([\d.]+,\d{2})/u',
        'credits' => '/RECIBO ANTERIOR\s+([\d.]+,\d{2})/u',
    ];

    /** Lo más que se deja descomprimir de cada parte del PDF: el extracto ocupa mucho menos. */
    private const DECODE_MEMORY_LIMIT = 16 * 1024 * 1024;

    /** La referencia del movimiento: sólo cifras. */
    private const REFERENCE_PATTERN = '/^\d{6,}$/';

    /**
     * Si el contenido es un PDF.
     *
     * @param string $raw Contenido del fichero subido.
     */
    public static function looksLikePdf(string $raw): bool
    {
        return str_starts_with($raw, self::SIGNATURE);
    }

    /**
     * Lee el extracto como el de una sola cuenta sin IBAN: el que trae el PDF es el del
     * banco que la liquida, no el de la tarjeta, así que la cuenta la elige quien lo sube.
     *
     * @param string $raw Contenido del PDF.
     *
     * @throws Norma43Exception Si no es un extracto de tarjeta o sus saldos no cuadran.
     */
    public function read(string $raw): Norma43File
    {
        return self::fromText(self::text($raw));
    }

    /**
     * Lo mismo que {@see read()} a partir del texto ya sacado del PDF.
     *
     * @param string $text El texto del PDF, una línea por renglón.
     *
     * @throws Norma43Exception
     */
    public static function fromText(string $text): Norma43File
    {
        if (!str_contains($text, self::TITLE)) {
            throw new Norma43Exception('El PDF no es un «Extracto liquidación de tarjeta de crédito». De la tarjeta sólo se lee ése; de la cuenta del banco, sube el Norma 43 o la hoja de Excel.');
        }
        [$from, $to] = self::period($text);
        [$opening, $rows] = self::rows($text);
        $movements = [];
        $balance = $opening;
        foreach ($rows as [$date, $texts, $amount, $after, $line]) {
            $movements[] = new Norma43Movement($date, $date, '', '', self::signed($balance, $amount, $after, $line), self::reference($texts), '', '', self::details($texts));
            $balance = $after;
        }
        self::assertSummary($text, $opening, $balance);

        // En el libro, lo dispuesto es lo que se debe: negativo.
        return new Norma43File([new Norma43Account('', '', '', $from, $to, -$opening, -$balance, '', $movements)], []);
    }

    /**
     * El texto de todas las páginas.
     *
     * @throws Norma43Exception
     */
    private static function text(string $raw): string
    {
        $config = new Config();
        $config->setDecodeMemoryLimit(self::DECODE_MEMORY_LIMIT);
        try {
            return (new Parser([], $config))->parseContent($raw)->getText();
        } catch (\Throwable $e) {
            // Un PDF roto hace fallar al lector de muchas maneras, no sólo con excepciones.
            throw new Norma43Exception('No se puede leer el PDF: bájalo otra vez de la app de Fiare.', 0, $e);
        }
    }

    /**
     * Que el saldo final de la tabla es el del resumen de la liquidación: si no, falta
     * una línea (la última, que la cadena de saldos no ve) o sobra.
     *
     * @param int $opening Saldo dispuesto anterior, en céntimos.
     * @param int $closing Saldo dispuesto tras la última línea leída, en céntimos.
     *
     * @throws Norma43Exception
     */
    private static function assertSummary(string $text, int $opening, int $closing): void
    {
        $totals = array_map(static fn (string $pattern): ?int => preg_match($pattern, $text, $m) === 1 ? self::cents($m[1]) : null, self::SUMMARY_PATTERNS);
        if (\in_array(null, $totals, true)) {
            throw new Norma43Exception('No encuentro el resumen de la liquidación (GASTOS y RECIBO ANTERIOR) en el PDF.');
        }
        $expected = $opening + $totals['charges'] - $totals['credits'];
        if ($expected !== $closing) {
            throw new Norma43Exception(sprintf('Las líneas leídas acaban en %s y el resumen del PDF dice %s: falta o sobra algún movimiento. Bájalo otra vez de la app de Fiare.', self::money($closing), self::money($expected)));
        }
    }

    /**
     * El día siguiente al corte anterior y el día de corte de este periodo.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     *
     * @throws Norma43Exception
     */
    private static function period(string $text): array
    {
        if (preg_match(self::PERIOD_PATTERN, $text, $m) !== 1) {
            throw new Norma43Exception('No encuentro el «Periodo de Liquidación» en el PDF.');
        }

        return [self::date($m[1], 'd-m-Y')->modify('+1 day'), self::date($m[2], 'd-m-Y')];
    }

    /**
     * El saldo dispuesto inicial y las líneas de movimiento, en el orden del PDF.
     *
     * @return array{0: int, 1: list<array{0: \DateTimeImmutable, 1: list<string>, 2: int, 3: int, 4: string}>} Cada línea: fecha, textos, importe sin signo, saldo tras ella y la línea tal cual.
     *
     * @throws Norma43Exception
     */
    private static function rows(string $text): array
    {
        $opening = null;
        $rows = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $raw) {
            $line = trim($raw);
            if (preg_match(self::LINE_PATTERN, $line, $m) !== 1) {
                continue;
            }
            $balance = $m[4] ?? '';
            $texts = array_values(array_filter(array_map('trim', preg_split('/\s{2,}|\t/u', $m[2]) ?: []), static fn (string $t): bool => $t !== ''));
            if ($opening === null && \in_array(self::OPENING, $texts, true)) {
                $opening = self::cents($balance !== '' ? $balance : $m[3]);
                continue;
            }
            if ($opening === null) {
                throw self::openingMissing();
            }
            if ($balance === '') {
                throw new Norma43Exception(sprintf('La línea «%s» no trae importe y saldo.', mb_substr($line, 0, 80)));
            }
            $rows[] = [self::date($m[1], 'd/m/Y'), $texts, self::cents($m[3]), self::cents($balance), $line];
        }
        if ($opening === null) {
            throw self::openingMissing();
        }

        return [$opening, $rows];
    }

    /**
     * El error de un PDF sin la línea del saldo anterior. Se da en cuanto aparece un
     * movimiento sin haberla visto: así no se confunde con una línea mal leída.
     */
    private static function openingMissing(): Norma43Exception
    {
        return new Norma43Exception(sprintf('No encuentro la línea «%s»: sin ella no se sabe con qué saldo empieza.', self::OPENING));
    }

    /**
     * El importe con el signo del libro, según cómo mueve el saldo dispuesto: si lo sube
     * es una compra (sale, negativo); si lo baja, un abono (entra, positivo).
     *
     * @throws Norma43Exception Si el saldo no cuadra de ninguna de las dos maneras.
     */
    private static function signed(int $before, int $amount, int $after, string $line): int
    {
        return match (true) {
            $before + $amount === $after => -$amount,
            $before - $amount === $after => $amount,
            default => throw new Norma43Exception(sprintf('Los saldos no cuadran en «%s»: falta o sobra algún movimiento. Bájalo otra vez de la app de Fiare.', mb_substr($line, 0, 80))),
        };
    }

    /**
     * La referencia del banco, si la línea la trae.
     *
     * @param list<string> $texts
     */
    private static function reference(array $texts): string
    {
        return array_values(array_filter($texts, static fn (string $t): bool => preg_match(self::REFERENCE_PATTERN, $t) === 1))[0] ?? '';
    }

    /**
     * Los textos sin la referencia: el concepto primero (el que se propone al anotar) y
     * luego el lugar.
     *
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private static function details(array $texts): array
    {
        return array_values(array_filter($texts, static fn (string $t): bool => preg_match(self::REFERENCE_PATTERN, $t) !== 1));
    }

    /**
     * Una fecha del PDF.
     *
     * @throws Norma43Exception
     */
    private static function date(string $value, string $format): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
        if ($date === false || $date->format($format) !== $value) {
            throw new Norma43Exception(sprintf('«%s» no es una fecha.', $value));
        }

        return $date;
    }

    /** Un saldo dispuesto en céntimos, para los mensajes: «1.234,56 €». */
    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.').' €';
    }

    /** Un importe del PDF («1.234,56» o «-12,00») en céntimos. */
    private static function cents(string $value): int
    {
        return (int) round((float) str_replace(['.', ','], ['', '.'], $value) * 100);
    }
}
