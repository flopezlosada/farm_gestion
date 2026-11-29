<?php

namespace App\Entity;

use App\Service\ConsumerGroup\Markup;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Gedmo\Mapping\Annotation as Gedmo;

/**
 * Ronda de pedido del GRUPO DE CONSUMO: un pedido colectivo de productos de uno o
 * varios terceros (fruta de temporada, aceite…) que la asociación NO produce y que se
 * reparte junto con la cesta semanal. Lo abre la comisión del grupo de consumo,
 * las socias se apuntan mientras está abierto, y en la fecha de entrega el
 * producto llega con la cesta del socio en su nodo.
 *
 * Estado del PLAZO (ver {@see canReceiveOrders()} y el servicio de transiciones):
 *   DRAFT      borrador: la comisión prepara productos y precios; las socias no
 *              lo ven. Se abre a mano, y abrirlo es lo que avisa a la asociación.
 *   OPEN       apuntes abiertos; las socias añaden/editan sus líneas.
 *   CLOSED     cerrado el plazo de apuntes; se agregan cantidades por producto.
 *   CANCELLED  no se alcanzó el mínimo (o se anula); nadie paga.
 *   DELIVERED  entregado con la cesta.
 *
 * Y aparte, el flag {@see $confirmed}: la comisión confirma que se supera el
 * mínimo del productor. SOLO entonces el pedido de las socias es vinculante y se
 * les pide el pago (fuera de la app, por transferencia). No es un estado del
 * plazo, y por eso está separado: un pedido confirmado sigue admitiendo apuntes
 * hasta que se cierra.
 *
 * El MÍNIMO del productor es UNA elección entre cuatro ({@see $minimumType}):
 *   - sin mínimo: el pedido sale seguro, así que queda confirmado al abrirlo;
 *   - importe total o nº de socias con pedido: los dos únicos calculables sin
 *     ambigüedad ({@see minimumReached()}); al alcanzarse,
 *     {@see \App\Service\ConsumerGroup\MinimumAutoConfirmer} lo confirma solo;
 *   - otro (una cantidad de un producto, algo sin concretar): se explica en
 *     {@see $minimumCondition} y la comisión confirma a mano viendo los agregados.
 * Antes «sin mínimo» y «a mano» compartían el mismo null, y por eso no había
 * forma de decir que un pedido no tiene mínimo. La app NO cobra en v1: las socias pagan por
 * transferencia como hoy.
 *
 * @ORM\Table(name="consumer_group_round")
 * @ORM\Entity(repositoryClass="App\Repository\ConsumerGroupRoundRepository")
 */
class ConsumerGroupRound
{
    /** El productor no pide mínimo: el pedido sale seguro desde que se abre. */
    public const MINIMUM_TYPE_NONE = 0;
    /** Mínimo expresado como importe total (€) del agregado de la ronda. */
    public const MINIMUM_TYPE_AMOUNT = 1;
    /** Mínimo expresado como nº de socias con pedido no vacío. */
    public const MINIMUM_TYPE_PARTICIPANTS = 2;
    /** Mínimo que no se calcula (se explica en la nota): se confirma a mano. */
    public const MINIMUM_TYPE_MANUAL = 3;

    /** Los dos tipos que la app sabe comprobar sola. */
    public const AUTOMATIC_MINIMUM_TYPES = [self::MINIMUM_TYPE_AMOUNT, self::MINIMUM_TYPE_PARTICIPANTS];

    public const MINIMUM_TYPE_LABELS = [
        self::MINIMUM_TYPE_NONE => 'Sin mínimo',
        self::MINIMUM_TYPE_AMOUNT => 'Importe total (€)',
        self::MINIMUM_TYPE_PARTICIPANTS => 'Nº de socias con pedido',
        self::MINIMUM_TYPE_MANUAL => 'Otro mínimo',
    ];

    public const STATUS_OPEN = 0;
    public const STATUS_CLOSED = 1;
    /** @deprecated El "confirmado" ya no es un estado del plazo, es el flag {@see $confirmed}. Se conserva el valor 2 solo para el backfill de la migración. */
    public const STATUS_CONFIRMED = 2;
    public const STATUS_CANCELLED = 3;
    public const STATUS_DELIVERED = 4;
    /**
     * Recién creado, sin abrir. EXISTE PARA QUE EL AVISO SALGA CUANDO LA COMISIÓN
     * QUIERE: antes el pedido nacía abierto y el aviso a toda la asociación salía
     * solo al guardar los productos por primera vez, con precios a medio ajustar
     * o el día que no tocaba. Y uno creado desde el panel del productor ni
     * siquiera avisaba: aparecía en el panel de las socias sin más.
     */
    public const STATUS_DRAFT = 5;

    /**
     * Etiquetas del ESTADO DEL PLAZO (borrador/abierto/cerrado/cancelado/entregado). El
     * "confirmado" es un flag aparte, no un estado (un pedido puede estar confirmado
     * y aún abierto).
     */
    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Borrador',
        self::STATUS_OPEN => 'Abierto',
        self::STATUS_CLOSED => 'Cerrado',
        self::STATUS_CANCELLED => 'Cancelado',
        self::STATUS_DELIVERED => 'Entregado',
    ];

    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     */
    private ?int $id = null;

    /**
     * Título de la ronda (p. ej. "Fruta de temporada — julio").
     * @ORM\Column(type="string", length=180)
     */
    #[Assert\NotBlank]
    #[Assert\Length(max: 180)]
    private string $title = '';

    /**
     * Productores del pedido (del catálogo persistente): decisión de la comisión
     * previa a los productos, y límite de qué catálogos puede ofrecer el pedido.
     * RESTRICT por el lado del productor: no se borra un productor con pedidos.
     * @ORM\ManyToMany(targetEntity="Producer")
     * @ORM\JoinTable(
     *     name="consumer_group_round_producer",
     *     joinColumns={@ORM\JoinColumn(name="round_id", referencedColumnName="id", onDelete="CASCADE")},
     *     inverseJoinColumns={@ORM\JoinColumn(name="producer_id", referencedColumnName="id", onDelete="RESTRICT")}
     * )
     * @ORM\OrderBy({"name": "ASC"})
     * @var Collection<int, Producer>
     */
    private Collection $producers;

    /**
     * @ORM\Column(type="smallint")
     */
    #[Assert\Choice(choices: [
        self::STATUS_DRAFT,
        self::STATUS_OPEN,
        self::STATUS_CLOSED,
        self::STATUS_CANCELLED,
        self::STATUS_DELIVERED,
    ])]
    private int $status = self::STATUS_DRAFT;

    /**
     * ¿Confirmado? Se ha alcanzado el mínimo del productor y el pedido se hará. Flag
     * INDEPENDIENTE del plazo: un pedido puede estar confirmado y aún ABIERTO a
     * apuntes/pagos/ampliaciones hasta el cierre. Abre el pago a las socias.
     * @ORM\Column(type="boolean")
     */
    private bool $confirmed = false;

    /**
     * Nota del mínimo del productor, informativa e independiente de
     * {@see $minimumType}/{@see $minimumValue} (p. ej. "sujeto a disponibilidad" o
     * un mínimo en una unidad que no se automatiza, como "50 kg de aceitunas").
     * @ORM\Column(type="string", length=255, nullable=true)
     */
    #[Assert\Length(max: 255)]
    private ?string $minimumCondition = null;

    /**
     * Qué mínimo pide el productor ({@see MINIMUM_TYPE_LABELS}). Nunca null: no
     * saberlo no es una opción, porque decide si el pedido es firme al abrirlo.
     * Solo importe y nº de socias se calculan solos: un mínimo en unidades de
     * producto ("50 kg") no, porque una ronda puede tener varios productos con
     * unidades distintas; ese va como «otro» y se confirma a mano.
     * @ORM\Column(type="smallint")
     */
    #[Assert\Choice(choices: [self::MINIMUM_TYPE_NONE, self::MINIMUM_TYPE_AMOUNT, self::MINIMUM_TYPE_PARTICIPANTS, self::MINIMUM_TYPE_MANUAL], message: 'Tipo de mínimo no válido.')]
    private int $minimumType = self::MINIMUM_TYPE_NONE;

    /**
     * Umbral del mínimo, en la unidad de {@see $minimumType}; solo con los tipos
     * automáticos, null en los demás. Decimal como string,
     * igual que el resto de importes/cantidades del módulo. Positivo estricto:
     * un umbral de 0 se cumpliría siempre (incluso con la ronda vacía), que
     * autoconfirmaría cualquier ronda con este tipo en cuanto alguien tocara un
     * apunte, sin que nadie lo haya pedido de verdad.
     * @ORM\Column(type="decimal", precision=8, scale=2, nullable=true)
     */
    #[Assert\Positive(message: 'El mínimo tiene que ser mayor que cero.')]
    private ?string $minimumValue = null;

    /**
     * Notas / descripción para las socias (opcional).
     * @ORM\Column(type="text", nullable=true)
     */
    private ?string $description = null;

    /**
     * Nota interna para el productor (lo que la comisión le pasa con el pedido).
     * @ORM\Column(type="text", nullable=true)
     */
    private ?string $providerNote = null;

    /**
     * Motivo de cancelación/rechazo, si la ronda se cae.
     * @ORM\Column(type="text", nullable=true)
     */
    private ?string $cancelReason = null;

    /**
     * Fechas de cada paso del ciclo (las estampa la máquina de estados al
     * transicionar). Trazabilidad de la ronda.
     * @ORM\Column(type="datetime", nullable=true)
     */
    private ?\DateTime $closedAt = null;

    /** @ORM\Column(type="datetime", nullable=true) */
    private ?\DateTime $confirmedAt = null;

    /** @ORM\Column(type="datetime", nullable=true) */
    private ?\DateTime $deliveredAt = null;

    /** @ORM\Column(type="datetime", nullable=true) */
    private ?\DateTime $cancelledAt = null;

    /**
     * Cuándo se avisó a la asociación de que este pedido está abierto.
     *
     * Es la memoria VISIBLE del aviso: la pantalla dice cuándo salió y el botón
     * cambia de «avisar» a «volver a avisar». Que no se mande dos veces lo
     * garantiza aparte el registro de efectos
     * ({@see \App\Service\ConsumerGroup\ConsumerGroupAnnouncer}); esta columna no
     * es el candado, es lo que lee la comisión.
     * @ORM\Column(type="datetime", nullable=true)
     */
    private ?\DateTime $announcedAt = null;

    /**
     * Día de cierre de apuntes (sin hora: la comisión sólo decide el día, no una
     * hora concreta). Admite apuntes durante todo ese día; pasado, la ronda ya no
     * debería recibir pedidos (el cierre efectivo lo hace la transición a CLOSED).
     * @ORM\Column(type="date")
     */
    #[Assert\NotNull]
    private ?\DateTime $ordersCloseAt = null;

    /**
     * Día de entrega del producto (se reparte con la cesta de esa semana). Puede
     * no conocerse todavía al abrir la ronda (depende del productor): se añade
     * después, antes de la entrega.
     * @ORM\Column(type="date", nullable=true)
     */
    private ?\DateTime $deliveryDate = null;

    /**
     * Incremento de gestión por defecto del pedido: lo heredan los productos que no
     * tienen uno propio. Solo tiene sentido con un productor gestionado por la comisión.
     * @ORM\Column(name="markup_type", type="string", length=10, nullable=true, enumType="App\Entity\MarkupType")
     */
    private ?MarkupType $markupType = null;

    /**
     * Valor del incremento por defecto, en la unidad de {@see $markupType} (% o €).
     * @ORM\Column(name="markup_value", type="decimal", precision=8, scale=2, nullable=true)
     */
    #[Assert\PositiveOrZero]
    private ?string $markupValue = null;

    /**
     * Quién abrió la ronda (comisión). Nullable: si se borra el User, la ronda
     * sobrevive sin autor.
     * @ORM\ManyToOne(targetEntity="User")
     * @ORM\JoinColumn(name="created_by_id", nullable=true, onDelete="SET NULL")
     */
    private ?User $createdBy = null;

    /**
     * Clave con la que se etiquetan las fotos PROPIAS del pedido en la tabla de
     * media polimórfica (`image.object_class`), como {@see ConsumerGroupProduct::OBJECT_CLASS}.
     */
    public const OBJECT_CLASS = 'consumergroupround';

    /**
     * Foto de portada del aviso de apertura: una de las de los productos del
     * pedido o una subida para el pedido. Null = se usa la primera foto de los
     * productos. SET NULL al borrar la imagen: la portada nunca debe dejar el
     * pedido sin poder borrarse ni romperlo, solo volver al criterio por defecto.
     * @ORM\ManyToOne(targetEntity="Image")
     * @ORM\JoinColumn(name="cover_image_id", nullable=true, onDelete="SET NULL")
     */
    private ?Image $coverImage = null;

    /**
     * Productos incluidos en esta ronda, con su precio de ronda ({@see ConsumerGroupRoundItem}).
     * @ORM\OneToMany(targetEntity="ConsumerGroupRoundItem", mappedBy="round", cascade={"persist", "remove"}, orphanRemoval=true)
     * @ORM\OrderBy({"sortOrder": "ASC", "id": "ASC"})
     * @var Collection<int, ConsumerGroupRoundItem>
     */
    private Collection $items;

    /**
     * Pedidos de las socias en esta ronda.
     * @ORM\OneToMany(targetEntity="ConsumerGroupOrder", mappedBy="round", cascade={"persist", "remove"}, orphanRemoval=true)
     * @var Collection<int, ConsumerGroupOrder>
     */
    private Collection $orders;

    /**
     * @Gedmo\Timestampable(on="create")
     * @ORM\Column(type="datetime")
     */
    private ?\DateTime $created = null;

    /**
     * @Gedmo\Timestampable(on="update")
     * @ORM\Column(type="datetime")
     */
    private ?\DateTime $updated = null;

    public function __construct()
    {
        $this->producers = new ArrayCollection();
        $this->items = new ArrayCollection();
        $this->orders = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;
        return $this;
    }

    /**
     * @return Collection<int, Producer>
     */
    public function getProducers(): Collection
    {
        return $this->producers;
    }

    public function hasProducer(Producer $producer): bool
    {
        return $this->producers->contains($producer);
    }

    public function addProducer(Producer $producer): self
    {
        if (!$this->producers->contains($producer)) {
            $this->producers->add($producer);
        }
        return $this;
    }

    public function removeProducer(Producer $producer): self
    {
        $this->producers->removeElement($producer);
        return $this;
    }

    /**
     * ¿Participa más de un productor? Un pedido mixto no admite productores
     * autogestionados ni mínimo automático ({@see validateProducers()}).
     */
    public function isMixed(): bool
    {
        return \count($this->producers) > 1;
    }

    /**
     * ¿Algún productor del pedido lo gestiona él mismo? Entonces fija sus precios y no
     * hay incremento de gestión. Nunca ocurre en un pedido mixto.
     */
    public function hasSelfManagedProducer(): bool
    {
        return $this->producers->exists(static fn (int $i, Producer $p): bool => $p->isSelfManaged());
    }

    /**
     * El productor del pedido cuando es uno solo; null si hay varios o ninguno.
     * Es la forma de preguntar «¿es este tu pedido?» sin asumir un único productor.
     */
    public function getSoleProducer(): ?Producer
    {
        return \count($this->producers) === 1 ? $this->producers->first() : null;
    }

    /**
     * Nombres de los productores, separados por coma y en orden alfabético, para
     * títulos, correos y tarjetas. Vacío si aún no tiene.
     */
    public function getProducerNames(): string
    {
        $names = array_map(static fn (Producer $p): string => $p->getName(), $this->producers->toArray());
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return implode(', ', $names);
    }

    /**
     * Reglas que unen a los productores con el resto del pedido: al menos uno,
     * ninguno autogestionado si es mixto (su panel asume un pedido propio), sin
     * mínimo automático si es mixto (un productor alcanzaría el suyo con compras
     * de otro) y ningún producto de un productor que ya no participa.
     */
    #[Assert\Callback]
    public function validateProducers(ExecutionContextInterface $context): void
    {
        if ($this->producers->isEmpty()) {
            $context->buildViolation('Elige al menos un productor.')->atPath('producers')->addViolation();

            return;
        }

        if ($this->isMixed()) {
            foreach ($this->producers as $producer) {
                if ($producer->isSelfManaged()) {
                    $context->buildViolation('{{ name }} lleva sus propios pedidos y no puede estar en un pedido con varios productores.')
                        ->setParameter('{{ name }}', $producer->getName())
                        ->atPath('producers')->addViolation();
                }
            }
            if ($this->hasAutomaticMinimum()) {
                $context->buildViolation('El mínimo automático no está disponible en pedidos con varios productores.')
                    ->atPath('producers')->addViolation();
            }
        }

        foreach ($this->items as $item) {
            $producer = $item->getProduct()?->getProducer();
            if ($producer !== null && !$this->producers->contains($producer)) {
                $context->buildViolation('{{ name }} ya tiene productos en este pedido: quítalos antes de quitarlo.')
                    ->setParameter('{{ name }}', $producer->getName())
                    ->atPath('producers')->addViolation();
            }
        }
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function setStatus(int $status): self
    {
        $this->status = $status;
        return $this;
    }

    /**
     * Etiqueta legible del estado actual.
     */
    public function getStatusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? 'Desconocido';
    }

    /**
     * ¿Admite apuntes de socias ahora mismo? Exige estar OPEN y que el plazo no
     * haya vencido.
     *
     * LA FECHA DE CIERRE ERA DECORATIVA. La comisión escribía «cierre: viernes»,
     * la pantalla lo enseñaba, y el domingo se seguía pudiendo apuntar gente
     * hasta que alguien entraba a cerrar el pedido a mano. Quien llegaba tarde
     * entraba, y quien se fiaba de la fecha para pasarle el pedido al productor
     * se encontraba cantidades nuevas después.
     *
     * Sin fecha se sigue admitiendo: es un pedido al que no le han puesto plazo
     * todavía, no uno vencido.
     *
     * NO ES EL CIERRE DEL PLAZO: el estado lo cambia la comisión cuando pasa el
     * pedido al productor ({@see \App\Service\ConsumerGroup\RoundStateMachine}).
     * Esto sólo impide apuntarse, que es lo que la fecha prometía. Por eso la
     * comisión sigue pudiendo tocar el pedido con el plazo vencido: para eso
     * está {@see canManageOrders()}.
     */
    public function canReceiveOrders(): bool
    {
        return $this->status === self::STATUS_OPEN && !$this->isOrdersDeadlinePassed();
    }

    /**
     * ¿Ha vencido ya la fecha de cierre de apuntes? Sin fecha, no: es un pedido
     * al que no le han puesto plazo todavía, no uno vencido. El día del cierre
     * aún cuenta como dentro de plazo.
     */
    public function isOrdersDeadlinePassed(): bool
    {
        return $this->ordersCloseAt !== null && $this->ordersCloseAt < new \DateTime('today');
    }

    /**
     * ¿Sigue en borrador, sin abrir a las socias?
     */
    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * ¿Puede la comisión gestionar (crear/editar) pedidos de socias y la
     * cabecera y productos de la ronda? En borrador, abierta o cerrada (antes de
     * cancelar/entregar). En borrador la comisión ya puede apuntar el pedido del
     * local o el de una socia que se lo ha pedido en persona: no se avisa a
     * nadie por ello.
     */
    public function canManageOrders(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_OPEN, self::STATUS_CLOSED], true);
    }

    /**
     * ¿Es un estado "vivo" que aparece en el panel del socio como accionable o
     * pendiente? (abierto o confirmado; cerrado es un limbo de gestión).
     */
    public function isConfirmed(): bool
    {
        return $this->confirmed;
    }

    /**
     * ¿Ya se entregó? Sólo entonces tiene sentido hablar de recogida: antes no
     * hay nada físico que recoger.
     */
    public function isDelivered(): bool
    {
        return $this->status === self::STATUS_DELIVERED;
    }

    /**
     * ¿Ya ha recogido TODA socia con pedido real? "Entregado" solo dice que
     * llegó al local, no que se lo hayan llevado — esto es lo segundo, y no es
     * un estado propio de la ronda (no hay transición de máquina de estados
     * para ello): se calcula solo, se pone al día sin que nadie tenga que
     * tocar nada, y deja de ser cierto si luego se desmarca una recogida.
     */
    public function isFullyPickedUp(): bool
    {
        if (!$this->isDelivered()) {
            return false;
        }

        $withOrder = false;
        foreach ($this->orders as $order) {
            if ($order->isEmpty()) {
                continue;
            }
            $withOrder = true;
            if (!$order->isPickedUp()) {
                return false;
            }
        }

        return $withOrder;
    }

    public function setConfirmed(bool $confirmed): self
    {
        $this->confirmed = $confirmed;
        return $this;
    }

    public function getMinimumCondition(): ?string
    {
        return $this->minimumCondition;
    }

    public function setMinimumCondition(?string $minimumCondition): self
    {
        $this->minimumCondition = $minimumCondition;
        return $this;
    }

    public function getMinimumType(): int
    {
        return $this->minimumType;
    }

    /**
     * Fija el tipo de mínimo. Si deja de ser automático, borra el umbral: un
     * umbral que ya no se vigila sólo confunde a quien lea la ronda después.
     */
    public function setMinimumType(int $minimumType): self
    {
        $this->minimumType = $minimumType;
        if (!$this->hasAutomaticMinimum()) {
            $this->minimumValue = null;
        }
        return $this;
    }

    public function getMarkupType(): ?MarkupType
    {
        return $this->markupType;
    }

    public function getMarkupValue(): ?string
    {
        return $this->markupValue;
    }

    /**
     * Fija el incremento por defecto del pedido; ambos null lo quitan.
     */
    public function setMarkup(?MarkupType $type, ?string $value): self
    {
        $this->markupType = $type;
        $this->markupValue = $value;
        return $this;
    }

    /**
     * Incremento por defecto del pedido, o null si no tiene.
     */
    public function getMarkup(): ?Markup
    {
        return Markup::fromStored($this->markupType, $this->markupValue);
    }

    public function getMinimumValue(): ?string
    {
        return $this->minimumValue;
    }

    /**
     * El mínimo de un vistazo, como lo diría una persona: "Sin mínimo",
     * "150,00 €", "10 socias", "Otro mínimo" (este último, con su nota al lado
     * en la pantalla).
     */
    public function getMinimumTypeLabel(): string
    {
        if (null === $this->minimumValue) {
            return self::MINIMUM_TYPE_LABELS[$this->minimumType] ?? (string) $this->minimumType;
        }

        return match ($this->minimumType) {
            self::MINIMUM_TYPE_AMOUNT => number_format((float) $this->minimumValue, 2, ',', '.') . ' €',
            self::MINIMUM_TYPE_PARTICIPANTS => sprintf('%d socias', (int) $this->minimumValue),
            default => self::MINIMUM_TYPE_LABELS[$this->minimumType] ?? (string) $this->minimumType,
        };
    }

    public function setMinimumValue(?string $minimumValue): self
    {
        $this->minimumValue = $minimumValue;
        return $this;
    }

    /**
     * Si el productor no pide mínimo: entonces el pedido es firme desde que se
     * abre.
     */
    public function hasNoMinimum(): bool
    {
        return $this->minimumType === self::MINIMUM_TYPE_NONE;
    }

    /**
     * Si el mínimo es de los que la app comprueba sola ({@see minimumReached()}).
     */
    public function hasAutomaticMinimum(): bool
    {
        return \in_array($this->minimumType, self::AUTOMATIC_MINIMUM_TYPES, true);
    }

    /**
     * ¿Se alcanza el mínimo automatizable con este agregado? Null si el mínimo
     * de la ronda no es automático (no hay, o se confirma a mano). Lógica pura:
     * recibe el resultado de {@see \App\Service\ConsumerGroup\OrderAggregator::aggregate()},
     * no vuelve a calcularlo.
     *
     * @param array{participantCount: int, total: float} $aggregate
     */
    public function minimumReached(array $aggregate): ?bool
    {
        if (!$this->hasAutomaticMinimum() || $this->minimumValue === null) {
            return null;
        }

        $threshold = (float) $this->minimumValue;

        return match ($this->minimumType) {
            // En CÉNTIMOS enteros, no en float directo: sumar varios round(x,2)
            // en coma flotante puede dar 149.99999999999997 en vez de 150.0, y
            // eso dejaría un pedido justo en el mínimo sin confirmarse hasta el
            // siguiente apunte. Redondear a entero antes de comparar lo evita
            // sin arrastrar bcmath (no es una dependencia del proyecto).
            self::MINIMUM_TYPE_AMOUNT => (int) round($aggregate['total'] * 100) >= (int) round($threshold * 100),
            self::MINIMUM_TYPE_PARTICIPANTS => $aggregate['participantCount'] >= $threshold,
            default => null,
        };
    }

    /**
     * Un mínimo automático sin umbral no da error campo a campo, pero deja la
     * ronda en un limbo: dice que vigila un mínimo que {@see minimumReached()}
     * nunca evalúa, sin ningún aviso de que no está vigilando nada. (El caso
     * contrario, umbral sin tipo automático, no puede darse: los setters lo
     * borran.)
     */
    #[Assert\Callback]
    public function validateAutomaticMinimumHasValue(ExecutionContextInterface $context): void
    {
        if ($this->hasAutomaticMinimum() && $this->minimumValue === null) {
            $context->buildViolation('Indica cuánto es el mínimo.')
                ->atPath('minimumValue')
                ->addViolation();
        }
    }

    /**
     * El pedido no puede llegar antes de que se cierren los apuntes: el productor
     * recibe el pedido con las cantidades definitivas cuando el plazo acaba. El
     * mismo día de cierre sí vale. Con una de las dos fechas sin poner no hay
     * nada que comparar (la de entrega puede quedar pendiente).
     */
    #[Assert\Callback]
    public function validateDeliveryNotBeforeClose(ExecutionContextInterface $context): void
    {
        if ($this->deliveryDate !== null && $this->ordersCloseAt !== null && $this->deliveryDate < $this->ordersCloseAt) {
            $context->buildViolation('La fecha de entrega no puede ser anterior al cierre de apuntes ({{ close }}).')
                ->setParameter('{{ close }}', $this->ordersCloseAt->format('d/m/Y'))
                ->atPath('deliveryDate')
                ->addViolation();
        }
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

    public function getProviderNote(): ?string
    {
        return $this->providerNote;
    }

    public function setProviderNote(?string $providerNote): self
    {
        $this->providerNote = $providerNote;
        return $this;
    }

    public function getCancelReason(): ?string
    {
        return $this->cancelReason;
    }

    public function setCancelReason(?string $cancelReason): self
    {
        $this->cancelReason = $cancelReason;
        return $this;
    }

    public function getClosedAt(): ?\DateTime
    {
        return $this->closedAt;
    }

    public function setClosedAt(?\DateTime $closedAt): self
    {
        $this->closedAt = $closedAt;
        return $this;
    }

    public function getConfirmedAt(): ?\DateTime
    {
        return $this->confirmedAt;
    }

    public function setConfirmedAt(?\DateTime $confirmedAt): self
    {
        $this->confirmedAt = $confirmedAt;
        return $this;
    }

    public function getDeliveredAt(): ?\DateTime
    {
        return $this->deliveredAt;
    }

    public function setDeliveredAt(?\DateTime $deliveredAt): self
    {
        $this->deliveredAt = $deliveredAt;
        return $this;
    }

    public function getCancelledAt(): ?\DateTime
    {
        return $this->cancelledAt;
    }

    public function setCancelledAt(?\DateTime $cancelledAt): self
    {
        $this->cancelledAt = $cancelledAt;
        return $this;
    }

    /**
     * Cuándo se avisó de la apertura, o null si todavía no se ha avisado.
     */
    public function getAnnouncedAt(): ?\DateTime
    {
        return $this->announcedAt;
    }

    public function setAnnouncedAt(?\DateTime $announcedAt): self
    {
        $this->announcedAt = $announcedAt;
        return $this;
    }

    public function getOrdersCloseAt(): ?\DateTime
    {
        return $this->ordersCloseAt;
    }

    /**
     * Trunca a medianoche: es un día, no un instante. Así {@see canReceiveOrders()}
     * compara días contra días aunque aún no se haya pasado por BBDD (la columna
     * `date` lo haría igualmente al persistir, pero el objeto en memoria debe
     * comportarse igual antes del flush).
     */
    public function setOrdersCloseAt(?\DateTime $ordersCloseAt): self
    {
        $this->ordersCloseAt = $ordersCloseAt !== null ? (clone $ordersCloseAt)->setTime(0, 0, 0) : null;
        return $this;
    }

    public function getDeliveryDate(): ?\DateTime
    {
        return $this->deliveryDate;
    }

    public function setDeliveryDate(?\DateTime $deliveryDate): self
    {
        $this->deliveryDate = $deliveryDate;
        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?User $createdBy): self
    {
        $this->createdBy = $createdBy;
        return $this;
    }

    /**
     * Portada elegida para el aviso, o null si se deja la automática.
     */
    public function getCoverImage(): ?Image
    {
        return $this->coverImage;
    }

    public function setCoverImage(?Image $coverImage): self
    {
        $this->coverImage = $coverImage;
        return $this;
    }

    /**
     * @return Collection<int, ConsumerGroupRoundItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(ConsumerGroupRoundItem $item): self
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $item->setRound($this);
        }
        return $this;
    }

    public function removeItem(ConsumerGroupRoundItem $item): self
    {
        if ($this->items->removeElement($item)) {
            if ($item->getRound() === $this) {
                $item->setRound(null);
            }
        }
        return $this;
    }

    /**
     * @return Collection<int, ConsumerGroupOrder>
     */
    public function getOrders(): Collection
    {
        return $this->orders;
    }

    public function addOrder(ConsumerGroupOrder $order): self
    {
        if (!$this->orders->contains($order)) {
            $this->orders->add($order);
            $order->setRound($this);
        }
        return $this;
    }

    public function removeOrder(ConsumerGroupOrder $order): self
    {
        if ($this->orders->removeElement($order)) {
            if ($order->getRound() === $this) {
                $order->setRound(null);
            }
        }
        return $this;
    }

    public function getCreated(): ?\DateTime
    {
        return $this->created;
    }

    public function getUpdated(): ?\DateTime
    {
        return $this->updated;
    }
}
