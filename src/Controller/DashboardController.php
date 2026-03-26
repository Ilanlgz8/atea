<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\EnergyDataProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(): RedirectResponse
    {
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function index(Request $request, EnergyDataProvider $provider): Response
    {
        $lat = (float) $request->query->get('lat', '43.55');
        $lon = (float) $request->query->get('lon', '7.01');
        $place = trim((string) $request->query->get('place', 'Camping 5 etoiles - Riviera Parc'));

        $lat = max(-90.0, min(90.0, $lat));
        $lon = max(-180.0, min(180.0, $lon));

        return $this->render('dashboard/index.html.twig', [
            'dashboard' => $provider->getDashboardData($lat, $lon, $place),
        ]);
    }
}
