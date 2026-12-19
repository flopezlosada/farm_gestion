<?php

namespace App\Service\Accounting\Norma43;

/**
 * Lee un extracto venga como venga: el fichero Norma 43 (cuaderno 43), la hoja de
 * movimientos en Excel que exporta la banca online o el PDF (el extracto de operaciones
 * de la cuenta o la liquidación de la tarjeta). Todos acaban en las mismas piezas, así
 * que lo que viene después (guardar, cuadrar, ligar) es uno solo.
 */
class BankStatementReader
{
    public function __construct(
        private readonly Norma43Reader $norma43,
        private readonly BankSpreadsheetReader $spreadsheet,
    ) {
    }

    /**
     * Lee el fichero según su contenido, no según su nombre.
     *
     * @param string $raw Contenido del fichero subido.
     *
     * @throws Norma43Exception Si no es un extracto válido en ninguno de los formatos.
     */
    public function read(string $raw): Norma43File
    {
        return match (true) {
            BankSpreadsheetReader::looksLikeSpreadsheet($raw) => $this->spreadsheet->read($raw),
            PdfText::isPdf($raw) => $this->readPdf(PdfText::extract($raw)),
            default => $this->norma43->read($raw),
        };
    }

    /**
     * El PDF de la cuenta o el de la tarjeta, según su título.
     *
     * @param string $text El texto del PDF.
     *
     * @throws Norma43Exception
     */
    private function readPdf(string $text): Norma43File
    {
        return BankAccountPdfReader::looksLikeAccountStatement($text)
            ? BankAccountPdfReader::fromText($text)
            : CardStatementPdfReader::fromText($text);
    }
}
