<?php

namespace App\Controller;

use App\Entity\ConsumerGroupEventLog;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\Image;
use App\Entity\Producer;
use App\Form\ConsumerGroupFamilyType;
use App\Form\ConsumerGroupVariantType;
use App\Form\ImageType;
use App\Service\ConsumerGroup\ConsumerGroupEventRecorder;
use App\Service\ConsumerGroup\ConsumerGroupFamilies;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Familias de variantes (camiseta roja / azul, tallas…) del catálogo de un productor.
 *
 * La familia solo agrupa y lleva las fotos comunes; cada variante es un producto
 * normal, que se gestiona desde su propia ficha. Acceso como el resto del catálogo:
 * feature-flag + ROLE_GESTION_GRUPO_CONSUMO, con la escritura exigida por access_control.
 */
#[IsGranted('FEATURE_GRUPO_CONSUMO')]
#[IsGranted('ROLE_GESTION_GRUPO_CONSUMO')]
class ConsumerGroupFamilyController extends AbstractController
{
    /**
     * Alta de una familia, sin variantes. Estas se añaden de una en una desde su ficha:
     * cada variante es un producto con su etiqueta, su unidad y su foto.
     */
    #[Route('/gestion/consumer-group/producers/{id}/families/new', name: 'consumer_group_family_new', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function new(Request $request, Producer $producer, ConsumerGroupFamilies $families, ConsumerGroupEventRecorder $recorder, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(ConsumerGroupFamilyType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $family = $families->create(
                $producer,
                (string) $data['name'],
                $data['description'],
                $form->get('photos')->getData() ?? [],
            );
            $recorder->record(ConsumerGroupEventLog::KIND_PRODUCT_CREATED, null, $this->getUser(), sprintf('Artículo "%s" añadido al catálogo de %s.', $family->getName(), $producer));
            $em->flush();
            $this->addFlash('success', 'Artículo creado. Añade ahora sus variantes, una a una.');

            return $this->redirectToRoute('consumer_group_family_show', ['id' => $family->getId()]);
        }

        return $this->render('consumer_group_family/new.html.twig', [
            'producer' => $producer,
            'form'     => $form->createView(),
        ]);
    }

    /**
     * Ficha de la familia: sus variantes, las fotos comunes y el alta de otra variante.
     */
    #[Route('/gestion/consumer-group/families/{id}', name: 'consumer_group_family_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(ConsumerGroupProductFamily $family, ConsumerGroupFamilies $families, EntityManagerInterface $em): Response
    {
        $canEdit = $this->isGranted('ROLE_GESTION_GRUPO_CONSUMO_EDIT');

        return $this->render('consumer_group_family/show.html.twig', [
            'family'     => $family,
            'photos'     => $this->photosOf($family, $em),
            'photo_form' => $canEdit ? $this->buildPhotoForm($family)->createView() : null,
            'variant_form' => $canEdit ? $this->buildVariantForm($family, $families->defaultsFor($family))->createView() : null,
        ]);
    }

    /**
     * Cambia el nombre y la descripción; el nombre de cada variante se recalcula.
     */
    #[Route('/gestion/consumer-group/families/{id}/edit', name: 'consumer_group_family_edit', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, ConsumerGroupProductFamily $family, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('consumer_group_family_edit_'.$family->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');
        } elseif ('' === trim((string) $request->request->get('name'))) {
            $this->addFlash('warning', 'El artículo necesita un nombre.');
        } else {
            $family->setName(mb_substr(trim((string) $request->request->get('name')), 0, 150));
            $description = trim((string) $request->request->get('description'));
            $family->setDescription('' === $description ? null : $description);
            $em->flush();
            $this->addFlash('success', 'Artículo actualizado.');
        }

        return $this->redirectToRoute('consumer_group_family_show', ['id' => $family->getId()]);
    }

    /**
     * Añade una variante a la familia, con la unidad y la foto que se elijan.
     */
    #[Route('/gestion/consumer-group/families/{id}/variants', name: 'consumer_group_family_add_variant', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addVariant(Request $request, ConsumerGroupProductFamily $family, ConsumerGroupFamilies $families, EntityManagerInterface $em): Response
    {
        $form = $this->buildVariantForm($family, $families->defaultsFor($family));
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('warning', $error->getMessage());
            }
        } else {
            try {
                $data = $form->getData();
                $families->addVariant($family, (string) $data['label'], $data['unit'], $data['category'], (bool) $data['halfUnits'], $form->get('photo')->getData());
                $em->flush();
                $this->addFlash('success', 'Variante añadida.');
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('warning', $e->getMessage());
            }
        }

        return $this->redirectToRoute('consumer_group_family_show', ['id' => $family->getId()]);
    }

    /**
     * Formulario de la siguiente variante, rellenado con los valores de la última.
     *
     * @param array<string, mixed> $defaults
     */
    private function buildVariantForm(ConsumerGroupProductFamily $family, array $defaults): FormInterface
    {
        return $this->createForm(ConsumerGroupVariantType::class, $defaults, [
            'action' => $this->generateUrl('consumer_group_family_add_variant', ['id' => $family->getId()]),
        ]);
    }

    /**
     * Añade una foto a la galería de la familia.
     */
    #[Route('/gestion/consumer-group/families/{id}/photo', name: 'consumer_group_family_photo', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function uploadPhoto(Request $request, ConsumerGroupProductFamily $family, EntityManagerInterface $em): Response
    {
        $image = new Image();
        $form = $this->buildPhotoForm($family, $image);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $image->setObjectClass(ConsumerGroupProductFamily::OBJECT_CLASS);
            $image->setForeignKey((string) $family->getId());
            $image->setSingle(false);
            if ('' === (string) $image->getTitle()) {
                $image->setTitle($family->getName());
            }
            $em->persist($image);
            $em->flush();
            $this->addFlash('success', 'Foto añadida.');
        } else {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('warning', $error->getMessage());
            }
        }

        return $this->redirectToRoute('consumer_group_family_show', ['id' => $family->getId()]);
    }

    /**
     * Quita una foto de la familia; comprueba que es de esta familia.
     */
    #[Route('/gestion/consumer-group/families/{id}/photo/{imageId}', name: 'consumer_group_family_photo_delete', methods: ['POST'], requirements: ['id' => '\d+', 'imageId' => '\d+'])]
    public function deletePhoto(Request $request, ConsumerGroupProductFamily $family, int $imageId, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('consumer_group_family_photo_'.$imageId, (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');
        } else {
            $photo = null;
            foreach ($this->photosOf($family, $em) as $candidate) {
                if ($candidate->getId() === $imageId) {
                    $photo = $candidate;
                }
            }
            if (null === $photo) {
                $this->addFlash('warning', 'La foto no existe o no pertenece a este artículo.');
            } else {
                $em->remove($photo);
                $em->flush();
                $this->addFlash('success', 'Foto quitada.');
            }
        }

        return $this->redirectToRoute('consumer_group_family_show', ['id' => $family->getId()]);
    }

    /**
     * @return Image[]
     */
    private function photosOf(ConsumerGroupProductFamily $family, EntityManagerInterface $em): array
    {
        return $em->getRepository(Image::class)->findForObject(ConsumerGroupProductFamily::OBJECT_CLASS, $family->getId());
    }

    private function buildPhotoForm(ConsumerGroupProductFamily $family, ?Image $image = null): FormInterface
    {
        return $this->createForm(ImageType::class, $image ?? new Image(), [
            'action'         => $this->generateUrl('consumer_group_family_photo', ['id' => $family->getId()]),
            'method'         => 'POST',
            'title_required' => false,
        ]);
    }
}
