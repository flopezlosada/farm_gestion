<?php

namespace App\Service\ConsumerGroup;

use App\Entity\ConsumerGroupCategory;
use App\Entity\ConsumerGroupEventLog;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Producer;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Alta de varios productos de un productor de una vez, uno por foto.
 *
 * Cada fila trae nombre, categoría, unidad y su foto. Las filas válidas se
 * guardan todas en una transacción; las que fallan se devuelven con su motivo
 * para que quien gestiona repita solo esas. Categorías y unidades se cargan en
 * una consulta cada una, no una por fila.
 */
class ConsumerGroupBulkProducts
{
    /** Filas por envío: PHP admite 20 ficheros por petición (`max_file_uploads`). */
    public const MAX_ROWS = 20;

    /** Peso máximo de cada foto (ya reducida en el navegador). */
    private const MAX_PHOTO_SIZE = '6M';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
        private readonly ConsumerGroupProductPhotos $photos,
        private readonly ConsumerGroupEventRecorder $recorder,
    ) {
    }

    /**
     * Crea los productos de las filas válidas.
     *
     * @param list<array{name?: mixed, category?: mixed, unit?: mixed, file?: mixed}> $rows filas tal como llegan del formulario
     *
     * @return array{created: int, errors: array<int, string>} productos creados y, por número de fila (desde 1), el motivo de las rechazadas
     */
    public function create(Producer $producer, array $rows, ?User $user): array
    {
        $rows = array_slice(array_values($rows), 0, self::MAX_ROWS);
        $categories = $this->indexById(ConsumerGroupCategory::class, $this->idsOf($rows, 'category'));
        $units = $this->indexById(ConsumerGroupUnit::class, $this->idsOf($rows, 'unit'));
        $nextOrder = $producer->getProducts()->count();

        $errors = [];
        $valid = [];
        foreach ($rows as $i => $row) {
            $product = (new ConsumerGroupProduct())
                ->setProducer($producer)
                ->setName(trim((string) ($row['name'] ?? '')))
                ->setCategory($categories[(int) ($row['category'] ?? 0)] ?? null)
                ->setUnit($units[(int) ($row['unit'] ?? 0)] ?? null)
                ->setSortOrder($nextOrder + count($valid));
            $file = ($row['file'] ?? null) instanceof UploadedFile ? $row['file'] : null;

            $violations = $this->validator->validate($product);
            if (null !== $file) {
                $violations->addAll($this->validator->validate($file, new Assert\Image(maxSize: self::MAX_PHOTO_SIZE)));
            }
            if (count($violations) > 0) {
                $errors[$i + 1] = $violations->get(0)->getMessage();
                continue;
            }
            $valid[] = [$product, $file];
        }

        $this->em->wrapInTransaction(function () use ($valid, $producer, $user): void {
            foreach ($valid as [$product, $file]) {
                $this->photos->persistWithPhotos(
                    $product,
                    null === $file ? [] : [$file],
                    fn () => $this->recorder->record(ConsumerGroupEventLog::KIND_PRODUCT_CREATED, null, $user, sprintf('Producto "%s" añadido al catálogo de %s.', $product->getName(), $producer)),
                );
            }
        });

        return ['created' => count($valid), 'errors' => $errors];
    }

    /**
     * Ids distintos y no vacíos de un campo en todas las filas.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<int>
     */
    private function idsOf(array $rows, string $field): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) ($row[$field] ?? 0),
            $rows,
        ))));
    }

    /**
     * Carga de golpe las entidades activas con esos ids, indexadas por id.
     *
     * @param class-string<ConsumerGroupCategory|ConsumerGroupUnit> $class
     * @param list<int>                                              $ids
     *
     * @return array<int, ConsumerGroupCategory|ConsumerGroupUnit>
     */
    private function indexById(string $class, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $byId = [];
        foreach ($this->em->getRepository($class)->findBy(['id' => $ids, 'active' => true]) as $entity) {
            $byId[$entity->getId()] = $entity;
        }

        return $byId;
    }
}
