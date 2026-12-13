<?php

namespace App\Service\Accounting\Norma43;

/**
 * Lee un extracto venga como venga: el fichero Norma 43 (cuaderno 43), la hoja de
 * movimientos en Excel que exporta la banca online o el PDF de liquidación de la
 * tarjeta. Todos acaban en las mismas piezas, así que lo que viene después (guardar, cuadrar, ligar) es uno solo.
 */
class BankStatementReader
{
    public function __construct(
        private readonly Norma43Reader $norma43,
        private readonly BankSpreadsheetReader $spreadsheet,
        private readonly CardStatementPdfReader $cardPdf,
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
            CardStatementPdfReader::looksLikePdf($raw) => $this->cardPdf->read($raw),
            default => $this->norma43->read($raw),
        };
    }
}
