<?php

namespace App\Controller;

use App\Service\Staff\LaboralSummary;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * El panel de Personal: lo que espera decisión de quien lleva el personal.
 *
 * La portada de gestión no se lo enseña al administrador (ve sólo su sección de
 * gobierno) ni a quien entra a /work, así que el menú Personal lo enlaza aquí.
 * Pinta la misma sección que la portada ({@see LaboralSummary}).
 */
#[Route('/gestion/staff/panel')]
#[IsGranted('FEATURE_LABORAL')]
#[IsGranted('ROLE_GESTION_LABORAL')]
class StaffPanelController extends AbstractController
{
    /**
     * @param LaboralSummary $laboral Resumen de lo pendiente.
     * @return Response
     */
    #[Route('', name: 'staff_panel', methods: ['GET'])]
    public function index(LaboralSummary $laboral): Response
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Madrid'));

        return $this->render('Default/dashboard.html.twig', [
            'dash' => ['laboral' => $laboral->build($today, $this->isGranted('ROLE_ADMIN'))],
        ]);
    }
}
