<?php

namespace App\Controller;

use App\Entity\ConsumerGroupEventLog;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\Image;
use App\Entity\Producer;
use App\Form\ConsumerGroupFamilyType;
use App\Form\ImageType;
use App\Service\ConsumerGroup\ConsumerGroupEventRecorder;
use App\Service\ConsumerGroup\ConsumerGroupFamilies;
use App\Service\ConsumerGroup\VariantLabels;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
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
     * Alta de una familia: de las opciones («Color: roja, azul» × «Talla: S, M, L»)
     * salen todas las variantes de una vez.
     */
    #[Route('/gestion/consumer-group/producers/{id}/families/new', name: 'consumer_group_family_new', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function new(Request $request, Producer $producer, ConsumerGroupFamilies $families, ConsumerGroupEventRecorder $recorder, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(ConsumerGroupFamilyType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            try {
                $labels = VariantLabels::fromSpec((string) $data['options']);
            } catch (\InvalidArgumentException $e) {
                $form->get('options')->addError(new FormError($e->getMessage()));
            }

            if ($form->isValid()) {
                $family = $families->create(
                    $producer,
                    (string) $data['name'],
                    $data['description'],
                    $data['category'],
                    $data['unit'],
                    (bool) $data['halfUnits'],
                    $labels,
                    $form->get('photos')->getData() ?? [],
                );
                $recorder->record(ConsumerGroupEventLog::KIND_PRODUCT_CREATED, null, $this->getUser(), sprintf('Artículo "%s" añadido con %d variantes al catálogo de %s.', $family->getName(), count($labels), $producer));
                $em->flush();
                $this->addFlash('success', sprintf('Artículo creado con %d variantes.', count($labels)));

                return $this->redirectToRoute('consumer_group_family_show', ['id' => $family->getId()]);
            }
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
    public function show(ConsumerGroupProductFamily $family, EntityManagerInterface $em): Response
    {
        $canEdit = $this->isGranted('ROLE_GESTION_GRUPO_CONSUMO_EDIT');

        return $this->render('consumer_group_family/show.html.twig', [
            'family'     => $family,
            'photos'     => $this->photosOf($family, $em),
            'photo_form' => $canEdit ? $this->buildPhotoForm($family)->createView() : null,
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
     * Añade una variante suelta a una familia existente.
     */
    #[Route('/gestion/consumer-group/families/{id}/variants', name: 'consumer_group_family_add_variant', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addVariant(Request $request, ConsumerGroupProductFamily $family, ConsumerGroupFamilies $families, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('consumer_group_family_variant_'.$family->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');
        } else {
            try {
                $families->addVariant($family, (string) $request->request->get('label'));
                $em->flush();
                $this->addFlash('success', 'Variante añadida.');
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('warning', $e->getMessage());
            }
        }

        return $this->redirectToRoute('consumer_group_family_show', ['id' => $family->getId()]);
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
