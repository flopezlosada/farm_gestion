<?php

namespace App\Service\Staff;

/**
 * Una fila del panel de Personal: un asunto, a dónde ir a resolverlo y cuánto pesa.
 */
final class PanelItem
{
    /** Tonos que entiende la plantilla del panel. */
    public const TONES = ['ochre', 'terra', 'sky', 'green'];

    /**
     * @param string  $title  Qué pasa, en una frase.
     * @param ?string $detail Quién o desde cuándo.
     * @param string  $url    Pantalla donde se resuelve.
     * @param string  $metric Etiqueta o número de la derecha.
     * @param string  $tone   Uno de {@see self::TONES}.
     */
    public function __construct(
        public readonly string $title,
        public readonly ?string $detail,
        public readonly string $url,
        public readonly string $metric,
        public readonly string $tone,
    ) {
        if (!in_array($tone, self::TONES, true)) {
            throw new \InvalidArgumentException(sprintf('Tono desconocido "%s".', $tone));
        }
    }
}
