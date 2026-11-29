<?php

namespace App\Controller;

use App\Entity\ConsumerGroupEventLog;
use App\Entity\ConsumerGroupOrder;
use App\Entity\ConsumerGroupPaymentMethod;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupRound;
use App\Entity\ConsumerGroupRoundItem;
use App\Entity\MarkupType;
use App\Entity\Partner;
use App\Entity\Producer;
use App\Entity\User;
use App\Form\ConsumerGroupRoundType;
use App\Repository\ConsumerGroupEventLogRepository;
use App\Repository\ConsumerGroupOrderLineRepository;
use App\Repository\ConsumerGroupOrderRepository;
use App\Repository\ConsumerGroupRoundItemRepository;
use App\Repository\ConsumerGroupRoundRepository;
use App\Repository\PartnerRepository;
use App\Service\ConsumerGroup\ConsumerGroupAnnouncer;
use App\Service\ConsumerGroup\ConsumerGroupEventRecorder;
use App\Service\ConsumerGroup\FamilyGrouper;
use App\Service\ConsumerGroup\ConsumerGroupNotifier;
use App\Service\ConsumerGroup\ConsumerGroupRoundCover;
use App\Service\ConsumerGroup\InvalidRoundTransition;
use App\Service\ConsumerGroup\ConsumerGroupStats;
use App\Service\ConsumerGroup\ItemsChangeNotifier;
use App\Service\ConsumerGroup\MinimumAutoConfirmer;
use App\Service\ConsumerGroup\OrderAggregator;
use App\Service\ConsumerGroup\OrderEditor;
use App\Service\ConsumerGroup\PriceLocked;
use App\Service\ConsumerGroup\ProducerOrderCsv;
use App\Service\ConsumerGroup\RoundItemEditor;
use App\Service\ConsumerGroup\RoundPricing;
use App\Service\ConsumerGroup\RoundStateMachine;
use App\Service\Email\EmailPreviewFactory;
use App\Service\Notification\NotificationPreferences;
use App\Service\Notification\NotificationTopic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Gestión del GRUPO DE CONSUMO para la comisión: pedidos colectivos sobre el
 * catálogo de productores, seguimiento de apuntes y transiciones de estado.
 *
 * Acceso: feature-flag de rodaje + ROLE_GESTION_GRUPO_CONSUMO; la escritura la exige
 * access_control con _EDIT sobre ^/gestion/consumer-group.
 */
#[Route('/gestion/consumer-group')]
#[IsGranted('FEATURE_GRUPO_CONSUMO')]
#[IsGranted('ROLE_GESTION_GRUPO_CONSUMO')]
class ConsumerGroupController extends AbstractController
{
    /**
     * Listado de pedidos con el nº de pedidos de cada uno (sin N+1).
     */
    #[Route('/', name: 'consumer_group_index', methods: ['GET'])]
    public function index(Request $request, ConsumerGroupRoundRepository $rounds, ConsumerGroupOrderRepository $orders): Response
    {
        $filters = [
            'producer' => ((int) $request->query->get('producer', '')) ?: null,
            'status'   => '' !== (string) $request->query->get('status', '') ? (int) $request->query->get('status') : null,
            'from'     => trim((string) $request->query->get('from', '')) ?: null,
            'to'       => trim((string) $request->query->get('to', '')) ?: null,
        ];

        return $this->render('consumer_group/index.html.twig', [
            // La tira de cifras de arriba cuenta SIEMPRE sobre el total, no
            // sobre lo filtrado: es el resumen global, el filtro es para la tabla.
            'all_rounds'   => $rounds->findAllForManagement(),
            'rounds'       => $rounds->findFilteredForManagement($filters),
            'order_counts' => $orders->countByRound(),
            'producers'    => $rounds->findProducersWithRounds(),
            'statuses'     => ConsumerGroupRound::STATUS_LABELS,
            'filters'      => $filters,
        ]);
    }

    /**
     * Analítica del grupo de consumo: cifras globales y agregados por productor,
     * producto y socia (sobre pedidos realizados).
     */
    #[Route('/stats', name: 'consumer_group_stats', methods: ['GET'])]
    public function stats(ConsumerGroupStats $stats): Response
    {
        return $this->render('consumer_group/stats.html.twig', [
            'global'      => $stats->global(),
            'by_producer' => $stats->byProducer(),
            'by_product'  => $stats->byProduct(),
            'by_partner'  => $stats->byPartner(),
            'statuses'    => ConsumerGroupRound::STATUS_LABELS,
        ]);
    }

    /**
     * Ficha de una socia DENTRO del grupo de consumo: sus cifras (rondas en las
     * que ha participado, gasto acumulado) y el detalle de todos sus pedidos.
     * No es la ficha general de socia ({@see \App\Controller\PartnerController}):
     * esta vive en el módulo y solo enseña lo suyo del grupo de consumo.
     */
    #[Route('/partners/{id}', name: 'consumer_group_partner_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function partnerShow(Partner $partner, ConsumerGroupStats $stats, ConsumerGroupOrderRepository $orders): Response
    {
        return $this->render('consumer_group/partner_show.html.twig', [
            'partner' => $partner,
            'stats'   => $stats->forPartner($partner),
            'orders'  => $orders->findByPartner($partner),
        ]);
    }

    /**
     * Crear un pedido. Nace en BORRADOR (las socias no lo ven ni se avisa a
     * nadie) y se siembra con los productos activos del
     * catálogo de cada productor; luego se ajustan en la
     * pantalla de productos del pedido.
     */
    #[Route('/new', name: 'consumer_group_new', methods: ['GET', 'POST'])]
    public function new(Request $request, RoundItemEditor $itemEditor, ConsumerGroupEventRecorder $recorder, EntityManagerInterface $em): Response
    {
        $round = new ConsumerGroupRound();
        $form = $this->createForm(ConsumerGroupRoundType::class, $round);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $itemEditor->seedFromCatalog($round);
            $round->setCreatedBy($this->getUser());
            $em->persist($round);
            $recorder->record(ConsumerGroupEventLog::KIND_ROUND_CREATED, $round, $this->getUser(), 'Pedido creado.');
            $em->flush();
            $this->addFlash('success', 'Pedido creado en borrador. Revisa los productos y precios: las socias no lo verán hasta que lo abras.');

            return $this->redirectToRoute('consumer_group_items', ['id' => $round->getId()]);
        }

        return $this->render('consumer_group/new.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    /**
     * Ficha del pedido: productos, apuntes agregados y transiciones disponibles.
     */
    #[Route('/{id}', name: 'consumer_group_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(ConsumerGroupRound $round, OrderAggregator $aggregator, RoundStateMachine $machine, ConsumerGroupAnnouncer $announcer, ConsumerGroupEventLogRepository $events): Response
    {
        // Pedidos no vacíos del pedido, ordenados por socia, con su total y estado
        // de pago, más un resumen de cobro para la comisión.
        $socias = [];
        $paidCount = 0;
        $paidTotal = 0.0;
        $pendingTotal = 0.0;
        foreach ($round->getOrders() as $order) {
            if ($order->isEmpty()) {
                continue;
            }
            $socias[] = $order;
            if ($order->isPaid()) {
                ++$paidCount;
                $paidTotal += $order->getTotal();
            } else {
                $pendingTotal += $order->getTotal();
            }
        }
        usort($socias, static fn (ConsumerGroupOrder $a, ConsumerGroupOrder $b): int => strcmp((string) $a->getPartner(), (string) $b->getPartner()));

        return $this->render('consumer_group/show.html.twig', [
            'round'       => $round,
            'aggregate'   => $aggregator->aggregate($round),
            'transitions' => $machine->allowedTransitions($round),
            'can_confirm' => $machine->canConfirm($round),
            'can_open'    => $machine->canOpen($round),
            'open_blockers' => $round->isDraft() ? $machine->openBlockers($round) : [],
            // La regla de cuándo tiene sentido avisar vive en el announcer, no
            // repetida en la plantilla: si cambia, cambia en un sitio.
            'can_announce' => $announcer->canAnnounce($round),
            'socias'      => $socias,
            'activity'    => $events->findByRound($round),
            'payment'     => [
                'count'        => count($socias),
                'paidCount'    => $paidCount,
                'paidTotal'    => round($paidTotal, 2),
                'pendingTotal' => round($pendingTotal, 2),
            ],
        ]);
    }

    /**
     * Editar la cabecera del pedido. Los productores se pueden ampliar; quitar uno
     * solo si ya no tiene productos en el pedido ({@see ConsumerGroupRound::validateProducers()}).
     *
     * Mientras la comisión pueda gestionarlo, y no sólo mientras admita apuntes:
     * pasado el plazo, ajustar la fecha de entrega o la nota al productor sigue
     * haciendo falta —de hecho es justo entonces cuando se habla con él—.
     */
    #[Route('/{id}/edit', name: 'consumer_group_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, ConsumerGroupRound $round, ConsumerGroupEventRecorder $recorder, MinimumAutoConfirmer $autoConfirmer, ConsumerGroupRoundCover $covers, EntityManagerInterface $em): Response
    {
        if (!$round->canManageOrders()) {
            $this->addFlash('warning', 'Este pedido ya no se puede editar.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        $candidates = $covers->candidates($round);
        $form = $this->createForm(ConsumerGroupRoundType::class, $round, ['cover_choices' => $candidates]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Una foto subida gana a la que se haya marcado: es la última voluntad.
            $upload = $form->get('coverFile')->getData();
            if ($upload instanceof UploadedFile) {
                $covers->attachUpload($round, $upload);
            }
            $recorder->record(ConsumerGroupEventLog::KIND_ROUND_UPDATED, $round, $this->getUser(), 'Datos del pedido actualizados.');
            $em->flush();

            // Cambiar el mínimo puede dejarlo cumplido (o quitarlo del todo): se
            // confirma igual que si lo hubiera movido un apunte.
            $wasConfirmed = $round->isConfirmed();
            $autoConfirmer->checkAndConfirm($round);
            $this->addFlash('success', !$wasConfirmed && $round->isConfirmed()
                ? 'Pedido actualizado y confirmado: ya no queda mínimo que esperar. Se ha avisado a las socias apuntadas.'
                : 'Pedido actualizado.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        // Por id, para pintar cada opción de portada con su foto.
        $coverImages = [];
        foreach ($candidates as $image) {
            $coverImages[$image->getId()] = $image;
        }

        return $this->render('consumer_group/edit.html.twig', [
            'round'        => $round,
            'form'         => $form->createView(),
            'cover_images' => $coverImages,
        ]);
    }

    /**
     * Productos del pedido: elegir qué productos del catálogo del productor entran
     * y a qué precio de pedido. Mientras la comisión pueda gestionarlo.
     */
    #[Route('/{id}/items', name: 'consumer_group_items', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function items(
        Request $request,
        ConsumerGroupRound $round,
        RoundItemEditor $itemEditor,
        ConsumerGroupEventRecorder $recorder,
        EntityManagerInterface $em,
        ConsumerGroupOrderLineRepository $orderLines,
        ConsumerGroupOrderRepository $orders,
        ItemsChangeNotifier $itemsChangeNotifier,
        ConsumerGroupRoundItemRepository $roundItemRepo,
        ValidatorInterface $validator,
        RoundPricing $pricing,
    ): Response {
        // Confirmado, entregado o cancelado: los productos y precios ya no se tocan, pero
        // un pedido anterior al desglose se puede desglosar (el precio final no cambia).
        $breakdownOnly = !$round->canManageOrders();
        $managed = !$round->hasSelfManagedProducer();
        if ($breakdownOnly && (!$managed || $round->getItems()->isEmpty())) {
            $this->addFlash('warning', 'Este pedido ya no admite cambios en sus productos.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        // Catálogo a mostrar: productos activos de los productores + los que ya están en la
        // pedido (aunque se hayan desactivado, para no perderlos sin querer). Solo los
        // del pedido si ya no se pueden añadir ni quitar.
        $catalog = [];
        foreach ($breakdownOnly ? [] : $round->getProducers() as $producer) {
            foreach ($producer->getActiveProducts() as $product) {
                $catalog[$product->getId()] = $product;
            }
        }
        $existingItemByProductId = [];
        foreach ($round->getItems() as $item) {
            if ($item->getProduct() !== null) {
                $catalog[$item->getProduct()->getId()] = $item->getProduct();
                $existingItemByProductId[$item->getProduct()->getId()] = $item;
            }
        }

        // Productos con pedidos REALES de socias (cantidad > 0): su precio queda
        // fijado. Cambiarlo ahora falsearía lo que esa socia ya vio y aceptó al
        // apuntarse (y, tras confirmar, lo que ya ha pagado).
        $lockedProductIds = [];
        foreach ($existingItemByProductId as $productId => $item) {
            if ($breakdownOnly || $orderLines->findWithQuantityForItem($item) !== []) {
                $lockedProductIds[$productId] = true;
            }
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('consumer_group_items_'.$round->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('warning', 'Token de seguridad inválido.');

                return $this->redirectToRoute('consumer_group_items', ['id' => $round->getId()]);
            }

            $included = $request->request->all('include');
            if ($breakdownOnly) {
                // Ni se añade ni se quita nada: lo enviado no manda, valen los productos del pedido.
                $included = array_fill_keys(array_keys($existingItemByProductId), '1');
            }
            $prices = $request->request->all('price');
            $form = $this->readPricingForm($request);

            $desired = [];
            foreach ($catalog as $id => $product) {
                $item = $existingItemByProductId[$id] ?? null;
                $entry = [
                    'product'  => $product,
                    'included' => isset($included[$id]),
                    'price'    => $this->normalizeDecimal($prices[$id] ?? '0'),
                ];
                if (isset($lockedProductIds[$id])) {
                    // El precio no viaja del formulario para un producto bloqueado:
                    // se ignora lo enviado y se conserva el de la ronda, venga lo
                    // que venga en la petición (no es solo UX, es la garantía).
                    $entry['price'] = $item->getPrice();
                }
                if ($managed) {
                    $entry = $this->managedEntry($entry, $item, $form, $id, $round->isDraft(), isset($lockedProductIds[$id]));
                }
                $desired[] = $entry;
            }

            if (!array_filter($desired, static fn (array $entry): bool => $entry['included'])) {
                $this->addFlash('warning', 'El pedido necesita al menos un producto: no se ha guardado.');

                return $this->redirectToRoute('consumer_group_items', ['id' => $round->getId()]);
            }

            // La restricción de precio vive en la entidad (ConsumerGroupRoundItem::$price,
            // #[Assert\Positive]): se valida aquí explícitamente, ronda a ronda, porque
            // el flush del alta (seedFromCatalog) SÍ deja precios a 0 a propósito —solo
            // se exige un precio real al guardar de verdad desde esta pantalla.
            $zeroPriceProducts = [];
            foreach ($desired as $entry) {
                if (!$entry['included']) {
                    continue;
                }
                // Con precio del productor, lo que se exige es ese precio: el final sale de él.
                $managedEntry = ($entry['mode'] ?? 'plain') === 'managed';
                $violations = $validator->validatePropertyValue(
                    ConsumerGroupRoundItem::class,
                    $managedEntry ? 'producerPrice' : 'price',
                    $managedEntry ? $entry['producerPrice'] : $entry['price'],
                );
                if (count($violations) > 0) {
                    $zeroPriceProducts[] = $entry['product']->getName();
                }
            }
            if ($zeroPriceProducts !== []) {
                $this->addFlash('warning', sprintf('Falta poner precio a: %s. No se ha guardado.', implode(', ', $zeroPriceProducts)));

                return $this->redirectToRoute('consumer_group_items', ['id' => $round->getId()]);
            }

            // Productos que se están QUITANDO y que alguna socia ya tenía pedidos de
            // verdad (cantidad > 0): quitarlos borra esas líneas en cascada sin dejar
            // rastro. Se pide confirmación explícita antes de aplicar nada.
            $removalsWithOrders = [];
            foreach ($desired as $entry) {
                if ($entry['included']) {
                    continue;
                }
                $item = $existingItemByProductId[$entry['product']->getId()] ?? null;
                if ($item === null) {
                    continue;
                }
                $affectedLines = $orderLines->findWithQuantityForItem($item);
                if ($affectedLines !== []) {
                    $removalsWithOrders[] = ['product' => $entry['product'], 'item' => $item, 'lines' => $affectedLines];
                }
            }

            if ($removalsWithOrders !== [] && '1' !== $request->request->get('confirm_removal')) {
                // El estado que se enseña es el RECIÉN ENVIADO, no el de BBDD: si
                // se vuelve a guardar tras confirmar, tiene que salir exactamente
                // lo que la comisión acaba de marcar, no lo de antes.
                $submittedPrice = [];
                foreach ($desired as $entry) {
                    $submittedPrice[$entry['product']->getId()] = $entry['price'];
                }

                return $this->render('consumer_group/items.html.twig', [
                    'round'                => $round,
                    'catalog'              => array_values($catalog),
                    'catalog_groups'       => FamilyGrouper::group($catalog, static fn (ConsumerGroupProduct $p): ConsumerGroupProduct => $p),
                    'current_price'        => $submittedPrice,
                    'included'             => $included,
                    'removals_with_orders' => $removalsWithOrders,
                    'locked_product_ids'   => $lockedProductIds,
                    'managed'              => $managed,
                    'breakdown_only'       => $breakdownOnly,
                    'pricing_form'         => $form,
                    'item_by_product'      => $existingItemByProductId,
                ]);
            }

            // Antes de aplicar: quién se queda sin un producto que ya tenía pedido
            // (para avisar después de guardar), y si esto es una ronda con apuntes
            // reales a la que se le está AÑADIENDO un producto nuevo.
            $removedAffectedPartners = [];
            $removedProductNames = [];
            foreach ($removalsWithOrders as $removal) {
                $removedProductNames[] = $removal['product']->getName();
                foreach ($removal['lines'] as $line) {
                    $partner = $line->getOrder()?->getPartner();
                    if ($partner !== null) {
                        $removedAffectedPartners[$partner->getId()] = $partner;
                    }
                }
            }

            $addedProductNames = [];
            foreach ($desired as $entry) {
                if ($entry['included'] && !isset($existingItemByProductId[$entry['product']->getId()])) {
                    $addedProductNames[] = $entry['product']->getName();
                }
            }

            try {
                // Un formulario sin el campo del incremento del pedido (petición recortada,
                // página vieja) significa «sin cambios», no «quita el incremento».
                if ($managed && !$breakdownOnly && $request->request->has('round_markup_type')) {
                    $pricing->changeRoundMarkup($round, $form['round_type'], $form['round_value']);
                }
                $itemEditor->apply($round, $desired);
            } catch (PriceLocked | \InvalidArgumentException $e) {
                // Nada se ha guardado: el EntityManager no se ha vaciado.
                $this->addFlash('warning', $e->getMessage().' No se ha guardado.');

                return $this->redirectToRoute('consumer_group_items', ['id' => $round->getId()]);
            }
            $recorder->record(ConsumerGroupEventLog::KIND_ITEMS_UPDATED, $round, $this->getUser(), 'Productos y precios del pedido actualizados.');
            $em->flush();

            // Avisar a quien ya tenía pedido en esta ronda: a quien pierde un
            // producto que había pedido, siempre; a todo el que ya tenía algo
            // pedido, si se ha añadido un producto nuevo (puede interesarle).
            // En borrador no: la socia aún no puede ver el pedido, y el aviso la
            // mandaría a una pantalla que no existe para ella.
            if (!$round->isDraft() && ($removedProductNames !== [] || $addedProductNames !== [])) {
                $affected = $removedAffectedPartners;
                if ($addedProductNames !== []) {
                    foreach ($orders->findWithLinesForRound($round) as $order) {
                        $partner = $order->getPartner();
                        if ($partner !== null && !$order->isEmpty()) {
                            $affected[$partner->getId()] = $partner;
                        }
                    }
                }

                $parts = [];
                if ($removedProductNames !== []) {
                    $parts[] = sprintf('se ha quitado: %s', implode(', ', $removedProductNames));
                }
                if ($addedProductNames !== []) {
                    $parts[] = sprintf('se ha añadido: %s', implode(', ', $addedProductNames));
                }
                $itemsChangeNotifier->notify($round, array_values($affected), ucfirst(implode('; ', $parts)).'. Revisa tu pedido.');
            }

            // NO SE AVISA DESDE AQUÍ: guardar productos es preparar el pedido, no
            // abrirlo. El aviso sale al abrirlo a mano ({@see self::announce()}).
            $this->addFlash('success', 'Productos del pedido actualizados.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        // Cantidades/estado actuales por producto para prellenar.
        $currentPrice = [];
        $included = [];
        foreach ($round->getItems() as $item) {
            if ($item->getProduct() !== null) {
                $currentPrice[$item->getProduct()->getId()] = $item->getPrice();
                $included[$item->getProduct()->getId()] = true;
            }
        }
        // Producto del catálogo añadido DESPUÉS de crear la ronda (seedFromCatalog
        // ya pasó): todavía no tiene item propio, así que no hay precio de esta
        // ronda que mostrar. Mismo criterio que al sembrar: el de su última ronda,
        // o 0 si nunca ha llevado precio.
        foreach ($catalog as $id => $product) {
            if (!isset($currentPrice[$id])) {
                $currentPrice[$id] = $roundItemRepo->findLastPriceForProduct($product) ?? '0';
            }
        }

        return $this->render('consumer_group/items.html.twig', [
            'round'              => $round,
            'catalog'            => array_values($catalog),
            'catalog_groups'     => FamilyGrouper::group($catalog, static fn (ConsumerGroupProduct $p): ConsumerGroupProduct => $p),
            'current_price'      => $currentPrice,
            'included'           => $included,
            'locked_product_ids' => $lockedProductIds,
            'managed'            => $managed,
            'breakdown_only'     => $breakdownOnly,
            'pricing_form'       => $this->pricingFormFromItems($round),
            'item_by_product'    => $existingItemByProductId,
        ]);
    }

    /**
     * Lee del formulario de productos del pedido lo que tiene que ver con el desglose
     * del precio: el incremento del pedido y, por producto, el precio del productor, el
     * incremento propio y si se da por revisado. Un tipo desconocido cuenta como «sin
     * incremento propio».
     *
     * @return array{round_type: ?MarkupType, round_value: ?string, producer_price: array<int|string, string>, markup_type: array<int|string, ?MarkupType>, markup_value: array<int|string, ?string>, reviewed: array<int|string, mixed>}
     */
    private function readPricingForm(Request $request): array
    {
        $roundType = MarkupType::tryFrom((string) $request->request->get('round_markup_type'));

        return [
            'round_type'     => $roundType,
            'round_value'    => $roundType === null ? null : $this->normalizeDecimal($request->request->get('round_markup_value')),
            'producer_price' => array_map($this->normalizeDecimal(...), $request->request->all('producer_price')),
            'markup_type'    => array_map(static fn (mixed $v): ?MarkupType => MarkupType::tryFrom((string) $v), $request->request->all('markup_type')),
            'markup_value'   => array_map($this->normalizeDecimal(...), $request->request->all('markup_value')),
            'reviewed'       => $request->request->all('reviewed'),
        ];
    }

    /**
     * Estado inicial del formulario de desglose, tal como está guardado en el pedido.
     *
     * @return array{round_type: ?MarkupType, round_value: ?string, producer_price: array<int, ?string>, markup_type: array<int, ?MarkupType>, markup_value: array<int, ?string>, reviewed: array<int, mixed>}
     */
    private function pricingFormFromItems(ConsumerGroupRound $round): array
    {
        $form = [
            'round_type'     => $round->getMarkupType(),
            'round_value'    => $round->getMarkupValue(),
            'producer_price' => [],
            'markup_type'    => [],
            'markup_value'   => [],
            'reviewed'       => [],
        ];
        foreach ($round->getItems() as $item) {
            $id = $item->getProduct()?->getId();
            if ($id === null) {
                continue;
            }
            $form['producer_price'][$id] = $item->getProducerPrice();
            $form['markup_type'][$id] = $item->getMarkupType();
            $form['markup_value'][$id] = $item->getMarkupValue();
        }

        return $form;
    }

    /**
     * Completa la entrada de un producto de un productor gestionado con el desglose
     * enviado, según {@see RoundItemEditor::apply()}:
     *   - producto con socias apuntadas, o sin desglosar con el pedido ya abierto: el
     *     precio final NO cambia; solo se puede poner o corregir el precio del productor
     *     y el incremento sale por diferencia;
     *   - resto: el dato es el precio del productor y el incremento propio.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $form  resultado de {@see readPricingForm()}
     * @return array<string, mixed>
     */
    private function managedEntry(array $entry, ?ConsumerGroupRoundItem $item, array $form, int $id, bool $draft, bool $locked): array
    {
        if ($item !== null && ($locked || ($item->getProducerPrice() === null && !$draft))) {
            $producerPrice = $form['producer_price'][$id] ?? '0';

            return $entry + ['mode' => 'breakdown', 'producerPrice' => (float) $producerPrice > 0 ? $producerPrice : null];
        }

        $type = $form['markup_type'][$id] ?? null;

        return $entry + [
            'mode'          => 'managed',
            'producerPrice' => $form['producer_price'][$id] ?? '0',
            'markupType'    => $type,
            'markupValue'   => $type === null ? null : ($form['markup_value'][$id] ?? '0'),
            'reviewed'      => isset($form['reviewed'][$id]),
        ];
    }

    /**
     * Guarda lo que la asociación encarga para el local, que se suma al pedido del
     * productor sin pertenecer a ninguna socia.
     *
     * Se edita desde la propia pantalla del pedido, junto al agregado: es ahí donde
     * la comisión ve lo que llevan pedido las socias y decide si completa. Mientras
     * pueda gestionar el pedido, y no sólo mientras admita apuntes: lo del local
     * suele decidirse con el plazo ya vencido, al hablar con el productor.
     */
    #[Route('/{id}/association-order', name: 'consumer_group_association_order', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function associationOrder(Request $request, ConsumerGroupRound $round, RoundItemEditor $itemEditor, ConsumerGroupEventRecorder $recorder, MinimumAutoConfirmer $autoConfirmer, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('consumer_group_association_order_'.$round->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        if (!$round->canManageOrders()) {
            $this->addFlash('warning', 'Este pedido ya no admite cambios.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        // TAL CUAL llegan: las cantidades las normaliza RoundItemEditor, igual que
        // las de las socias, para que el local pida los mismos bultos que ellas.
        $itemEditor->applyAssociationQuantities($this->desiredFrom($request, $round, 'association'));
        $recorder->record(ConsumerGroupEventLog::KIND_ASSOCIATION_ORDER_UPDATED, $round, $this->getUser(), 'Pedido para el local actualizado.');
        $em->flush();
        $autoConfirmer->checkAndConfirm($round);
        $this->addFlash('success', 'Guardado lo que se pide para el local.');

        return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
    }

    /**
     * Transición de estado (cerrar/cancelar/entregar/reabrir). Confirmar tiene su
     * propia pantalla ({@see self::confirm}).
     */
    #[Route('/{id}/transition', name: 'consumer_group_transition', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function transition(Request $request, ConsumerGroupRound $round, RoundStateMachine $machine, ConsumerGroupEventRecorder $recorder, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('consumer_group_transition_'.$round->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        $to = $request->request->getInt('to');
        try {
            $machine->transition($round, $to);
        } catch (InvalidRoundTransition $e) {
            $this->addFlash('warning', $e->getMessage());

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        // Al cancelar, guarda el motivo si se ha indicado.
        if ($to === ConsumerGroupRound::STATUS_CANCELLED) {
            $reason = trim((string) $request->request->get('reason'));
            if ($reason !== '') {
                $round->setCancelReason($reason);
            }
        }

        $recorder->record(ConsumerGroupEventLog::KIND_ROUND_TRANSITIONED, $round, $this->getUser(), sprintf('Pedido marcado como "%s".', $round->getStatusLabel()));
        $em->flush();
        $this->addFlash('success', sprintf('Pedido marcado como "%s".', $round->getStatusLabel()));

        return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
    }

    /**
     * Confirmar un pedido con paso intermedio: recuento de socias a avisar +
     * interruptor de email. El email es opcional y respeta el interruptor general.
     */
    #[Route('/{id}/confirm', name: 'consumer_group_confirm', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function confirm(Request $request, ConsumerGroupRound $round, RoundStateMachine $machine, ConsumerGroupNotifier $notifier, ConsumerGroupEventRecorder $recorder, EntityManagerInterface $em): Response
    {
        if (!$machine->canConfirm($round)) {
            $this->addFlash('warning', 'Este pedido no se puede confirmar en su estado actual.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('consumer_group_confirm_'.$round->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('warning', 'Token de seguridad inválido.');

                return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
            }

            $machine->confirm($round);
            $recorder->record(ConsumerGroupEventLog::KIND_ROUND_CONFIRMED, $round, $this->getUser(), 'Pedido confirmado.');
            $em->flush();

            if ($request->request->getBoolean('send_email')) {
                $producersResult = $notifier->notifyProducersConfirmed($round);
                $result = $notifier->notifyConfirmed($round);
                if (!$result['enabled']) {
                    $this->addFlash('warning', 'Pedido confirmado. El email NO se envió: el interruptor general de correo está apagado.');
                } else {
                    $msg = sprintf('Pedido confirmado. Enviados %d email(s).', $result['sent']);
                    if ($result['skippedNoEmail'] > 0) {
                        $msg .= sprintf(' %d socia(s) sin email.', $result['skippedNoEmail']);
                    }
                    if ($result['failed'] > 0) {
                        $msg .= sprintf(' %d fallo(s) de envío (ver logs).', $result['failed']);
                    }
                    $this->addFlash('success', $msg);
                }
                if ($producersResult['failed'] !== []) {
                    $this->addFlash('warning', sprintf('El correo NO llegó a: %s. Pásales el pedido a mano.', implode(', ', $producersResult['failed'])));
                }
                if ($producersResult['withoutEmail'] !== []) {
                    $this->addFlash('warning', sprintf('Sin email, pásale el pedido a mano a: %s.', implode(', ', $producersResult['withoutEmail'])));
                }
            } else {
                $this->addFlash('success', 'Pedido confirmado (sin aviso por email).');
            }

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        return $this->render('consumer_group/confirm.html.twig', [
            'round' => $round,
            'stats' => $notifier->recipientStats($round),
        ]);
    }

    /**
     * Abrir el borrador y avisar a la asociación, o volver a avisar de uno ya
     * abierto, con paso intermedio: a cuánta gente llega por cada vía antes de
     * mandar nada.
     *
     * ABRIR Y AVISAR SON UN SOLO PASO A PROPÓSITO: el borrador existe para que
     * la comisión decida cuándo sale el aviso, y un pedido abierto sin avisar
     * es justo el que no ve nadie. Primero se abre y se guarda, luego se avisa:
     * un aviso de un pedido que aún no admite apuntes mandaría a la gente a un
     * «no está abierto».
     *
     * Ver {@see ConsumerGroupAnnouncer}.
     */
    #[Route('/{id}/announce', name: 'consumer_group_announce', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function announce(Request $request, ConsumerGroupRound $round, ConsumerGroupAnnouncer $announcer, RoundStateMachine $machine, ConsumerGroupEventRecorder $recorder, MinimumAutoConfirmer $autoConfirmer, EntityManagerInterface $em): Response
    {
        $opening = $round->isDraft();
        if ($opening ? !$machine->canOpen($round) : !$announcer->canAnnounce($round)) {
            $this->addFlash('warning', $opening
                ? 'Todavía no se puede abrir el pedido. ' . implode(' ', $machine->openBlockers($round))
                : 'Sólo se avisa de un pedido abierto y con productos.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('consumer_group_announce_'.$round->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('warning', 'Token de seguridad inválido.');

                return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
            }

            if ($opening) {
                $machine->open($round);
                $recorder->record(ConsumerGroupEventLog::KIND_ROUND_TRANSITIONED, $round, $this->getUser(), 'Pedido abierto a las socias.');
                $em->flush();
                // Sin mínimo, abrir y confirmar son el mismo paso: tiene que
                // estar confirmado ANTES del aviso, que es el que cuenta a la
                // gente que apuntarse ya es firme.
                $autoConfirmer->checkAndConfirm($round);
            }

            // El reenvío sólo se ofrece si ya se avisó: es una orden humana
            // ("ese correo no llegó"), no algo que se marque de paso.
            $resend = null !== $round->getAnnouncedAt() && $request->request->getBoolean('resend');
            $result = $announcer->announce($round, $resend);

            $this->addFlash('success', sprintf(
                ($opening ? 'Pedido abierto. ' : '') . 'Aviso enviado: %d en la bandeja, %d por correo, %d al móvil.',
                $result['inbox'],
                $result['email'],
                $result['push'],
            ));

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        return $this->render('consumer_group/announce.html.twig', [
            'round' => $round,
            'audience' => $announcer->audience(),
        ]);
    }

    /**
     * Vista previa del correo de «pedido abierto» de ESTE pedido, tal como lo
     * recibiría quien la mira. No envía nada.
     */
    #[Route('/{id}/announce/preview', name: 'consumer_group_announce_preview', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function announcePreview(ConsumerGroupRound $round, EmailPreviewFactory $previews): Response
    {
        return new Response($previews->renderOpenEmail($round, $this->viewerPartner()));
    }

    /**
     * Manda el correo de «pedido abierto» de este pedido SOLO a quien lo pide,
     * para verlo en su bandeja real antes de avisar a la asociación.
     *
     * No deja constancia de aviso ni toca el registro de envíos: es una prueba.
     */
    #[Route('/{id}/announce/test', name: 'consumer_group_announce_test', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function announceTest(Request $request, ConsumerGroupRound $round, EmailPreviewFactory $previews, MailerInterface $mailer): Response
    {
        $back = $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        if (!$this->isCsrfTokenValid('consumer_group_announce_test_'.$round->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $back;
        }

        $user = $this->getUser();
        $address = $user instanceof User ? (string) $user->getEmail() : '';
        if ('' === $address) {
            $this->addFlash('warning', 'Tu cuenta no tiene correo al que mandar la prueba.');

            return $back;
        }

        try {
            $mailer->send($previews->openTestEmail($round, $this->viewerPartner(), $address));
            $this->addFlash('success', sprintf('Prueba enviada a %s.', $address));
        } catch (TransportExceptionInterface $e) {
            $this->addFlash('error', sprintf('No se pudo enviar la prueba: %s', $e->getMessage()));
        }

        return $back;
    }

    /**
     * La socia asociada a quien está mirando; si la cuenta no tiene ficha de
     * socia (una administradora sin cesta), una de ejemplo para el saludo.
     */
    private function viewerPartner(): Partner
    {
        $user = $this->getUser();

        return ($user instanceof User ? $user->getPartner() : null) ?? (new Partner())->setName('Ejemplo');
    }

    /**
     * Borrar un pedido. Sólo si no tiene pedidos (cancelar en su lugar si los tiene).
     */
    #[Route('/{id}/delete', name: 'consumer_group_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, ConsumerGroupRound $round, ConsumerGroupRoundCover $covers, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('consumer_group_delete_'.$round->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        if (!$round->getOrders()->isEmpty()) {
            $this->addFlash('warning', 'No se puede borrar un pedido con pedidos. Cancélala en su lugar.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        $covers->discardOwnPhotos($round);
        $em->remove($round);
        $em->flush();
        $this->addFlash('success', 'Pedido borrada.');

        return $this->redirectToRoute('consumer_group_index');
    }

    /**
     * Apuntar a una socia en el pedido desde gestión (la comisión pide por ella).
     * Selecciona la socia y las cantidades por producto.
     */
    #[Route('/{id}/orders/new', name: 'consumer_group_order_new', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function orderNew(Request $request, ConsumerGroupRound $round, OrderEditor $editor, ConsumerGroupEventRecorder $recorder, MinimumAutoConfirmer $autoConfirmer, EntityManagerInterface $em, PartnerRepository $partnerRepository, NotificationPreferences $preferences): Response
    {
        if (!$round->canManageOrders()) {
            $this->addFlash('warning', 'No se pueden añadir pedidos en el estado actual del pedido.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        // Sólo socias interesadas en el grupo de consumo (no lo han silenciado
        // en su pantalla de avisos): sin fila = lo quiere, así que hoy esto casi
        // no filtra nada, y va estrechando la lista según la gente vaya apagando
        // el tema.
        $partners = $preferences->filterAny($partnerRepository->findActiveMembers(), NotificationTopic::CONSUMER_GROUP);
        usort(
            $partners,
            static fn (Partner $a, Partner $b): int => [$a->getName(), $a->getSurname()] <=> [$b->getName(), $b->getSurname()]
        );

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('consumer_group_order_new_'.$round->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('warning', 'Token de seguridad inválido.');

                return $this->redirectToRoute('consumer_group_order_new', ['id' => $round->getId()]);
            }

            $partner = $em->getRepository(Partner::class)->find($request->request->getInt('partner'));
            if ($partner === null || !$partner->isMember()) {
                $this->addFlash('warning', 'Elige una socia.');

                return $this->redirectToRoute('consumer_group_order_new', ['id' => $round->getId()]);
            }

            // Evitar duplicar: si su familia ya tiene pedido, lo editamos en su lugar.
            $existing = $em->getRepository(ConsumerGroupOrder::class)->findOneByRoundAndPartner($round, $partner);
            $order = $existing ?? new ConsumerGroupOrder($round, $partner);

            $editor->apply($order, $this->desiredFrom($request, $round));
            if ($order->getId() === null && $order->isEmpty()) {
                $this->addFlash('info', 'No se apuntó ninguna cantidad; no se ha creado el pedido.');

                return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
            }
            $em->persist($order);
            $recorder->record(
                $existing === null ? ConsumerGroupEventLog::KIND_ORDER_CREATED : ConsumerGroupEventLog::KIND_ORDER_UPDATED,
                $round,
                $this->getUser(),
                sprintf('Pedido de %s %s desde gestión.', $partner, $existing === null ? 'apuntado' : 'actualizado'),
            );
            $em->flush();
            $autoConfirmer->checkAndConfirm($round);
            $this->addFlash('success', 'Pedido apuntado.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        return $this->render('consumer_group_order/new.html.twig', [
            'round'    => $round,
            'partners' => $partners,
        ]);
    }

    /**
     * Editar el pedido de una socia desde gestión (corregir cantidades).
     */
    #[Route('/orders/{id}/edit', name: 'consumer_group_order_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function orderEdit(Request $request, ConsumerGroupOrder $order, OrderEditor $editor, ConsumerGroupEventRecorder $recorder, MinimumAutoConfirmer $autoConfirmer, EntityManagerInterface $em): Response
    {
        $round = $order->getRound();

        if (!$round->canManageOrders()) {
            $this->addFlash('warning', 'No se puede editar el pedido en el estado actual del pedido.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('consumer_group_order_edit_'.$order->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('warning', 'Token de seguridad inválido.');

                return $this->redirectToRoute('consumer_group_order_edit', ['id' => $order->getId()]);
            }

            $editor->apply($order, $this->desiredFrom($request, $round));
            $recorder->record(
                $order->isEmpty() ? ConsumerGroupEventLog::KIND_ORDER_EMPTIED : ConsumerGroupEventLog::KIND_ORDER_UPDATED,
                $round,
                $this->getUser(),
                sprintf('Pedido de %s %s desde gestión.', $order->getPartner(), $order->isEmpty() ? 'vaciado' : 'actualizado'),
            );
            $em->flush();
            $autoConfirmer->checkAndConfirm($round);
            $this->addFlash('success', 'Pedido actualizado.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);
        }

        // Cantidades actuales por item de pedido para prellenar.
        $quantities = [];
        foreach ($order->getLines() as $line) {
            if ($line->getRoundItem() !== null) {
                $quantities[$line->getRoundItem()->getId()] = $line->getQuantity();
            }
        }

        return $this->render('consumer_group_order/edit.html.twig', [
            'round'      => $round,
            'order'      => $order,
            'quantities' => $quantities,
        ]);
    }

    /**
     * Cancela el pedido de una socia desde gestión: lo vacía, igual que cuando ella
     * deja todas las cantidades a cero desde su panel. El pedido queda vacío (no sale
     * en el listado) y el hecho queda en la bitácora. Sólo con el pago pendiente: uno
     * ya cobrado, o dentro de un recibo enviado al banco, tiene dinero detrás y no se
     * deshace por aquí.
     */
    #[Route('/orders/{id}/cancel', name: 'consumer_group_order_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function orderCancel(Request $request, ConsumerGroupOrder $order, OrderEditor $editor, ConsumerGroupEventRecorder $recorder, MinimumAutoConfirmer $autoConfirmer, EntityManagerInterface $em): Response
    {
        $round = $order->getRound();
        $back = $this->redirectToRoute('consumer_group_show', ['id' => $round->getId()]);

        if (!$this->isCsrfTokenValid('consumer_group_order_cancel_'.$order->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $back;
        }

        if (!$round->canManageOrders()) {
            $this->addFlash('warning', 'No se puede cancelar el pedido en el estado actual del pedido.');

            return $back;
        }

        if ($order->isPaid() || $order->isInSentReceipt()) {
            $this->addFlash('warning', 'Este pedido ya está pagado o va en un recibo enviado al banco: no se puede cancelar desde aquí.');

            return $back;
        }

        if ($order->isEmpty()) {
            $this->addFlash('info', 'Este pedido ya estaba cancelado.');

            return $back;
        }

        $editor->apply($order, array_map(
            static fn (ConsumerGroupRoundItem $item): array => ['item' => $item, 'quantity' => '0'],
            $round->getItems()->toArray(),
        ));
        $recorder->record(
            ConsumerGroupEventLog::KIND_ORDER_EMPTIED,
            $round,
            $this->getUser(),
            sprintf('Pedido de %s cancelado desde gestión.', $order->getPartner()),
        );
        $em->flush();
        $autoConfirmer->checkAndConfirm($round);
        $this->addFlash('success', 'Pedido cancelado.');

        return $back;
    }

    /**
     * Construye las cantidades deseadas (item de pedido => cantidad en crudo) a
     * partir de un POST `<campo>[<roundItemId>]`. Compartido por apuntar y editar
     * el pedido de una socia (`quantity`) y por lo que se pide para el local
     * (`association`): el casado con los productos del pedido es el mismo.
     *
     * @return array<array{item: \App\Entity\ConsumerGroupRoundItem, quantity: mixed}>
     */
    private function desiredFrom(Request $request, ConsumerGroupRound $round, string $field = 'quantity'): array
    {
        // TAL CUAL llegan: las cantidades las normaliza el servicio que las guarda.
        // Antes pasaban por normalizeDecimal, que es el normalizador de los PRECIOS
        // —donde los decimales sí valen—, y por eso se podían colar «0,03 garrafas».
        $raw = $request->request->all($field);
        $desired = [];
        foreach ($round->getItems() as $item) {
            $desired[] = ['item' => $item, 'quantity' => $raw[$item->getId()] ?? '0'];
        }

        return $desired;
    }

    /**
     * Marca cómo ha pagado una socia su pedido (transferencia o metálico) o lo vuelve a
     * dejar pendiente (`via` vacío). El recibo no se marca aquí: lo pone el abono de la
     * remesa del grupo de consumo ({@see ConsumerGroupPaymentMethod::manual()}). Y un
     * pedido que va en un recibo ya enviado no se toca a mano: su pago lo lleva el banco
     * ({@see \App\Service\ConsumerGroup\ConsumerGroupReceiptSync}), y si se devuelve
     * se cierra desde la devolución. Es de contabilidad, no de la comisión del grupo.
     */
    #[Route('/orders/{id}/payment', name: 'consumer_group_order_payment', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_GESTION_CONTABILIDAD_EDIT')]
    public function payment(Request $request, ConsumerGroupOrder $order, ConsumerGroupEventRecorder $recorder, EntityManagerInterface $em): Response
    {
        $roundId = $order->getRound()->getId();
        $back = $this->redirectToRoute('consumer_group_show', ['id' => $roundId]);

        if (!$this->isCsrfTokenValid('consumer_group_order_payment_'.$order->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $back;
        }

        if ($order->isInSentReceipt()) {
            $this->addFlash('warning', 'Este pedido va en un recibo ya enviado al banco. Si lo devuelve, ciérralo desde la devolución del recibo.');

            return $back;
        }

        $raw = (string) $request->request->get('via');
        $via = $raw === '' ? null : ConsumerGroupPaymentMethod::tryFrom($raw);
        if ($raw !== '' && !\in_array($via, ConsumerGroupPaymentMethod::manual(), true)) {
            $this->addFlash('warning', 'Elige transferencia o metálico.');

            return $back;
        }

        $via === null ? $order->markUnpaid() : $order->markPaid($via);
        $recorder->record(
            ConsumerGroupEventLog::KIND_ORDER_PAYMENT_TOGGLED,
            $order->getRound(),
            $this->getUser(),
            $via === null
                ? sprintf('Pedido de %s marcado como pendiente de pago.', $order->getPartner())
                : sprintf('Pedido de %s marcado como pagado por %s.', $order->getPartner(), $via->label()),
        );
        $em->flush();

        return $back;
    }

    /**
     * Marca el pedido de una socia como recogido / pendiente de recoger. Lo
     * puede tocar la comisión desde gestión (esta acción) o la propia socia
     * desde su panel ({@see PanelConsumerGroupController::pickup()}).
     */
    #[Route('/orders/{id}/toggle-picked-up', name: 'consumer_group_order_toggle_picked_up', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function togglePickedUp(Request $request, ConsumerGroupOrder $order, ConsumerGroupEventRecorder $recorder, EntityManagerInterface $em): Response
    {
        $roundId = $order->getRound()->getId();

        if (!$this->isCsrfTokenValid('consumer_group_toggle_picked_up_'.$order->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $this->redirectToRoute('consumer_group_show', ['id' => $roundId]);
        }

        $order->setPickedUp(!$order->isPickedUp());
        $order->setPickedUpAt($order->isPickedUp() ? new \DateTime() : null);
        $recorder->record(
            ConsumerGroupEventLog::KIND_ORDER_PICKUP_TOGGLED,
            $order->getRound(),
            $this->getUser(),
            sprintf('Pedido de %s marcado como %s.', $order->getPartner(), $order->isPickedUp() ? 'recogido' : 'pendiente de recoger'),
        );
        $em->flush();

        return $this->redirectToRoute('consumer_group_show', ['id' => $roundId]);
    }

    /**
     * Export CSV del pedido AGREGADO al productor ({@see ProducerOrderCsv}). Con
     * `?producer=<id>` solo lo de ese productor, que es lo que se le pasa en un pedido
     * con varios; sin él, el pedido entero.
     */
    #[Route('/{id}/export', name: 'consumer_group_export', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function export(Request $request, ConsumerGroupRound $round, ProducerOrderCsv $csv): StreamedResponse
    {
        $producerId = $request->query->getInt('producer');
        $producer = null;
        if ($producerId > 0) {
            $producer = $round->getProducers()->findFirst(static fn (int $i, Producer $p): bool => $p->getId() === $producerId);
            if ($producer === null) {
                throw $this->createNotFoundException();
            }
        }

        return $csv->response($round, $producer);
    }

    /**
     * Normaliza un PRECIO enviado (coma → punto, vacío/negativo/no numérico → "0").
     *
     * Sólo precios: aquí los decimales son lo normal (42,50 € la garrafa). Las
     * CANTIDADES no pasan por aquí —se piden en unidades enteras— y las normaliza
     * {@see \App\Service\ConsumerGroup\OrderEditor}.
     */
    private function normalizeDecimal(mixed $value): string
    {
        // Un array anidado (`price[5][]=x`) o algo que no cabe en decimal(8,2) cuenta como
        // inválido: sin tope, un `1e9` llegaría a la BBDD y rompería el guardado.
        if (!is_scalar($value)) {
            return '0';
        }
        $normalized = str_replace(',', '.', (string) $value);
        if (!is_numeric($normalized) || (float) $normalized < 0 || (float) $normalized > 999999.99) {
            return '0';
        }

        return $normalized;
    }
}
