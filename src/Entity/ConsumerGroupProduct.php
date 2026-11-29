<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Producto del CATÁLOGO de un {@see Producer}: persistente y reutilizable entre
 * rondas. SIN precio: el precio vive en {@see ConsumerGroupRoundItem} porque
 * varía de una ronda a otra (arranca con el de la última ronda que lo llevó,
 * ver {@see \App\Repository\ConsumerGroupRoundItemRepository::findLastPriceForProduct()}).
 *
 * LA FOTO NO ES UNA COLUMNA DE AQUÍ. Se guarda como {@see Image} polimórfica
 * ({@see self::OBJECT_CLASS} + id), que es el mecanismo de subida que ya usa el
 * resto del proyecto —el LAR, el blog— con su carpeta, su borrado y su
 * `webPath`. Hubo una columna `image` de tipo string, declarada en julio «lista
 * para cuando se cablee el widget»: nunca se cableó, nadie la escribió, y montar
 * un segundo mecanismo de subida sólo para este módulo habría sido duplicar lo
 * que ya funciona.
 *
 * @ORM\Table(name="consumer_group_product")
 * @ORM\Entity(repositoryClass="App\Repository\ConsumerGroupProductRepository")
 */
class ConsumerGroupProduct
{
    /**
     * Discriminante de la media polimórfica ({@see Image::getObjectClass()}).
     * Mismo patrón que {@see LarProject::OBJECT_CLASS}.
     */
    public const OBJECT_CLASS = 'consumergroupproduct';

    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="Producer", inversedBy="products")
     * @ORM\JoinColumn(name="producer_id", nullable=false, onDelete="CASCADE")
     */
    #[Assert\NotNull]
    private ?Producer $producer = null;

    /**
     * Categoría del producto (verdura, fruta…). Opcional. SET NULL: borrar una
     * categoría no borra sus productos, solo los deja sin categorizar.
     * @ORM\ManyToOne(targetEntity="ConsumerGroupCategory")
     * @ORM\JoinColumn(name="category_id", nullable=true, onDelete="SET NULL")
     */
    private ?ConsumerGroupCategory $category = null;

    /**
     * @ORM\Column(type="string", length=180)
     */
    #[Assert\NotBlank]
    #[Assert\Length(max: 180)]
    private string $name = '';

    /**
     * Unidad de venta (kg, L, docena, garrafa de 5 L…). GLOBAL, no por
     * productor: así se puede comparar/sumar entre productos distintos
     * ({@see ConsumerGroupUnit}). RESTRICT: una unidad en uso no se borra, se
     * marca inactiva.
     * @ORM\ManyToOne(targetEntity="ConsumerGroupUnit")
     * @ORM\JoinColumn(name="unit_id", nullable=false, onDelete="RESTRICT")
     */
    #[Assert\NotNull]
    private ?ConsumerGroupUnit $unit = null;

    /**
     * ¿Se puede pedir en MEDIAS unidades (medio kilo, media caja)?
     *
     * Lo decide cada producto y no el formulario, que es lo que estaba mal: con
     * un paso decimal para todos, las flechas del campo llevaban a pedir «0,03
     * garrafas de 5 L». Una garrafa no se parte; medio kilo de queso sí se pide.
     *
     * Medias y no decimales libres: lo que se vende por peso en un grupo de
     * consumo se pide de medio en medio. Con decimales libres vuelve a colarse
     * el 0,03, y quien lo teclee no lo verá raro hasta que llegue al productor.
     * @ORM\Column(name="half_units", type="boolean", options={"default": false})
     */
    private bool $halfUnits = false;

    /**
     * Familia de la que este producto es una variante (color, talla…), o null si se
     * vende suelto. SET NULL: sin la familia, la variante sigue siendo un producto
     * válido con su nombre completo.
     * @ORM\ManyToOne(targetEntity="ConsumerGroupProductFamily", inversedBy="variants")
     * @ORM\JoinColumn(name="family_id", nullable=true, onDelete="SET NULL")
     */
    private ?ConsumerGroupProductFamily $family = null;

    /**
     * Qué distingue a esta variante dentro de su familia («Roja / M»).
     * @ORM\Column(name="variant_label", type="string", length=120, nullable=true)
     */
    #[Assert\Length(max: 120)]
    private ?string $variantLabel = null;

    /**
     * Descripción del producto (variedad, formato, origen…), opcional.
     * @ORM\Column(type="text", nullable=true)
     */
    private ?string $description = null;

    /**
     * Producto retirado del catálogo: no se ofrece en rondas nuevas, pero se conserva
     * (las rondas pasadas que lo usaron lo referencian por RoundItem).
     * @ORM\Column(type="boolean")
     */
    private bool $active = true;

    /**
     * Orden de presentación dentro del catálogo del productor.
     * @ORM\Column(type="smallint")
     */
    private int $sortOrder = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProducer(): ?Producer
    {
        return $this->producer;
    }

    public function setProducer(?Producer $producer): self
    {
        $this->producer = $producer;
        return $this;
    }

    public function getCategory(): ?ConsumerGroupCategory
    {
        return $this->category;
    }

    public function setCategory(?ConsumerGroupCategory $category): self
    {
        $this->category = $category;
        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function getFamily(): ?ConsumerGroupProductFamily
    {
        return $this->family;
    }

    public function setFamily(?ConsumerGroupProductFamily $family): self
    {
        $this->family = $family;
        $this->refreshName();

        return $this;
    }

    public function getVariantLabel(): ?string
    {
        return $this->variantLabel;
    }

    public function setVariantLabel(?string $variantLabel): self
    {
        $this->variantLabel = $variantLabel;
        $this->refreshName();

        return $this;
    }

    /**
     * ¿Es la variante de una familia?
     */
    public function isVariant(): bool
    {
        return null !== $this->family && null !== $this->variantLabel;
    }

    /**
     * El nombre de una variante es siempre «familia · etiqueta»: el pedido, el CSV
     * del productor y los correos lo leen de aquí y se entienden sin conocer la
     * familia. Se recalcula al cambiar la familia, la etiqueta o el nombre de la
     * familia; un producto suelto conserva el nombre que se le puso.
     */
    public function refreshName(): void
    {
        if ($this->isVariant()) {
            $this->name = mb_substr($this->family->getName().' · '.$this->variantLabel, 0, 180);
        }
    }

    public function getUnit(): ?ConsumerGroupUnit
    {
        return $this->unit;
    }

    public function setUnit(?ConsumerGroupUnit $unit): self
    {
        $this->unit = $unit;
        return $this;
    }

    /**
     * ¿Admite medias unidades? {@see $halfUnits}.
     */
    public function isHalfUnits(): bool
    {
        return $this->halfUnits;
    }

    public function setHalfUnits(bool $halfUnits): self
    {
        $this->halfUnits = $halfUnits;
        return $this;
    }

    /**
     * El salto con el que se pide este producto, para el campo del formulario y
     * para la normalización: media unidad o unidad entera.
     */
    public function orderStep(): float
    {
        return $this->halfUnits ? 0.5 : 1.0;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;
        return $this;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): self
    {
        $this->sortOrder = $sortOrder;
        return $this;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
