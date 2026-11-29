<?php

namespace App\Service\ConsumerGroup;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;

/**
 * Agrupa por familia lo que se lista de un pedido (productos del catálogo o items de
 * la ronda) para pintar un bloque por familia con sus variantes dentro.
 *
 * Una familia sale una sola vez, en la posición de su primera variante; lo que no
 * tiene familia sale suelto, cada cosa en su grupo, sin reordenar.
 */
final class FamilyGrouper
{
    /**
     * @template T of object
     *
     * @param iterable<T>                                 $entries
     * @param callable(T): ?ConsumerGroupProduct          $productOf producto de cada entrada
     *
     * @return list<array{family: ?ConsumerGroupProductFamily, entries: list<T>}>
     */
    public static function group(iterable $entries, callable $productOf): array
    {
        $groups = [];
        $positionByFamily = [];
        foreach ($entries as $entry) {
            $family = $productOf($entry)?->getFamily();
            if (null === $family) {
                $groups[] = ['family' => null, 'entries' => [$entry]];
                continue;
            }

            $key = $family->getId() ?? spl_object_id($family);
            if (!isset($positionByFamily[$key])) {
                $positionByFamily[$key] = count($groups);
                $groups[] = ['family' => $family, 'entries' => []];
            }
            $groups[$positionByFamily[$key]]['entries'][] = $entry;
        }

        return $groups;
    }
}
