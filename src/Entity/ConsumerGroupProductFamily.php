<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Agrupa las VARIANTES de un mismo artículo (camiseta roja / azul, tallas S / M / L).
 *
 * La familia NUNCA se vende: solo lleva lo común —nombre, descripción y fotos— y
 * cada variante es un {@see ConsumerGroupProduct} de pleno derecho. Por eso el pedido,
 * los pagos, el CSV del productor y las estadísticas funcionan igual que con un
 * producto suelto, y una familia no se puede añadir a un pedido por error.
 *
 * Las fotos son {@see Image} polimórficas ({@see self::OBJECT_CLASS} + id), como las
 * del producto.
 *
 * @ORM\Table(name="consumer_group_product_family")
 * @ORM\Entity(repositoryClass="App\Repository\ConsumerGroupProductFamilyRepository")
 */
class ConsumerGroupProductFamily
{
    /** Discriminante de la media polimórfica ({@see Image::getObjectClass()}). */
    public const OBJECT_CLASS = 'consumergroupfamily';

    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="Producer")
     * @ORM\JoinColumn(name="producer_id", nullable=false, onDelete="CASCADE")
     */
    #[Assert\NotNull]
    private ?Producer $producer = null;

    /**
     * @ORM\Column(type="string", length=150)
     */
    #[Assert\NotBlank]
    #[Assert\Length(max: 150)]
    private string $name = '';

    /**
     * @ORM\Column(type="text", nullable=true)
     */
    private ?string $description = null;

    /**
     * @ORM\OneToMany(targetEntity="ConsumerGroupProduct", mappedBy="family")
     * @ORM\OrderBy({"sortOrder": "ASC", "id": "ASC"})
     * @var Collection<int, ConsumerGroupProduct>
     */
    private Collection $variants;

    public function __construct()
    {
        $this->variants = new ArrayCollection();
    }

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

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Renombra la familia y, con ella, el nombre completo de cada variante
     * ({@see ConsumerGroupProduct::getName()}), que se muestra en todas partes.
     */
    public function setName(string $name): self
    {
        $this->name = $name;
        foreach ($this->variants as $variant) {
            $variant->refreshName();
        }

        return $this;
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

    /**
     * @return Collection<int, ConsumerGroupProduct>
     */
    public function getVariants(): Collection
    {
        return $this->variants;
    }

    /**
     * Añade una variante con su etiqueta («Roja / M»); el producto toma el nombre
     * «familia · etiqueta» y el productor de la familia.
     */
    public function addVariant(ConsumerGroupProduct $variant, string $label): self
    {
        if (!$this->variants->contains($variant)) {
            $this->variants->add($variant);
        }
        $variant->setProducer($this->producer);
        $variant->setFamily($this);
        $variant->setVariantLabel($label);

        return $this;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
