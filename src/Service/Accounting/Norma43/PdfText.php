<?php

namespace App\Service\Accounting\Norma43;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * El texto de un PDF de extracto, común a los lectores de PDF del banco.
 */
final class PdfText
{
    /** Marca del contenedor PDF. */
    private const SIGNATURE = '%PDF-';

    /** Lo más que se deja descomprimir de cada parte del PDF: un extracto ocupa mucho menos. */
    private const DECODE_MEMORY_LIMIT = 16 * 1024 * 1024;

    /**
     * Si el contenido es un PDF.
     *
     * @param string $raw Contenido del fichero subido.
     */
    public static function isPdf(string $raw): bool
    {
        return str_starts_with($raw, self::SIGNATURE);
    }

    /**
     * El texto de todas las páginas.
     *
     * @param string $raw Contenido del PDF.
     *
     * @throws Norma43Exception Si el PDF no se puede leer.
     */
    public static function extract(string $raw): string
    {
        $config = new Config();
        $config->setDecodeMemoryLimit(self::DECODE_MEMORY_LIMIT);
        try {
            return (new Parser([], $config))->parseContent($raw)->getText();
        } catch (\Throwable $e) {
            // Un PDF roto hace fallar al lector de muchas maneras, no sólo con excepciones.
            throw new Norma43Exception('No se puede leer el PDF: bájalo otra vez de la banca online.', 0, $e);
        }
    }
}
