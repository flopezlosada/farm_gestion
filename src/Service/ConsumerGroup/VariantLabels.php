<?php

namespace App\Service\ConsumerGroup;

/**
 * Genera las etiquetas de las variantes a partir de una descripción de opciones.
 *
 * Una línea por atributo, con sus valores separados por comas:
 *
 *     Color: roja, azul
 *     Talla: S, M, L
 *
 * produce el producto cartesiano («Roja / S», «Roja / M», … «Azul / L»). El nombre
 * del atributo es solo una guía para quien escribe: la etiqueta lleva los valores.
 */
final class VariantLabels
{
    /** Tope de variantes por alta: un error de tecleo no debe crear cientos de productos. */
    public const MAX_VARIANTS = 60;

    /** Longitud máxima de una etiqueta (columna variant_label). */
    private const MAX_LABEL = 120;

    /**
     * @return list<string> etiquetas, sin repetidas y en el orden de las opciones
     *
     * @throws \InvalidArgumentException si no hay opciones, hay demasiadas variantes
     *                                   o una etiqueta es demasiado larga
     */
    public static function fromSpec(string $spec): array
    {
        $axes = [];
        foreach (preg_split('/\R/u', $spec) ?: [] as $line) {
            $values = self::valuesOf($line);
            if ([] !== $values) {
                $axes[] = $values;
            }
        }

        if ([] === $axes) {
            throw new \InvalidArgumentException('Indica al menos una opción, por ejemplo «Color: roja, azul».');
        }

        $count = array_product(array_map('count', $axes));
        if ($count > self::MAX_VARIANTS) {
            throw new \InvalidArgumentException(sprintf('Salen %d variantes; el máximo por alta es %d.', $count, self::MAX_VARIANTS));
        }

        $labels = array_reduce(
            $axes,
            static fn (array $carry, array $values): array => [] === $carry
                ? $values
                : array_merge(...array_map(
                    static fn (string $prefix): array => array_map(static fn (string $v): string => $prefix.' / '.$v, $values),
                    $carry,
                )),
            [],
        );

        foreach ($labels as $label) {
            if (mb_strlen($label) > self::MAX_LABEL) {
                throw new \InvalidArgumentException(sprintf('La etiqueta «%s» es demasiado larga.', $label));
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * Valores de una línea («Color: roja, azul» → ['Roja', 'Azul']); sin los dos
     * puntos, toda la línea son valores.
     *
     * @return list<string>
     */
    private static function valuesOf(string $line): array
    {
        $values = str_contains($line, ':') ? substr($line, strpos($line, ':') + 1) : $line;

        $items = array_map(static fn (string $v): string => trim($v), explode(',', $values));
        $items = array_filter($items, static fn (string $v): bool => '' !== $v);

        return array_values(array_unique(array_map(
            static fn (string $v): string => mb_strtoupper(mb_substr($v, 0, 1)).mb_substr($v, 1),
            $items,
        )));
    }
}
