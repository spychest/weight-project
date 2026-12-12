<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Discovery\DiscoveryCatalog;
use App\Service\Discovery\DiscoveryGuide;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/mes-premiers-pas')]
final class DiscoveryController extends AbstractController
{
    #[Route('', name: 'app_discovery', methods: ['GET'])]
    public function index(DiscoveryGuide $guide): Response
    {
        $user = $this->account();

        return $this->render('discovery/index.html.twig', [
            'guide' => $guide->view($user),
            'hasProfile' => $user->getProfile() !== null,
        ]);
    }

    #[Route('/mission/{mission}/{action}', name: 'app_discovery_mission', requirements: ['action' => 'ignore|reactivate'], methods: ['POST'])]
    public function mission(string $mission, string $action, Request $request, DiscoveryGuide $guide): Response
    {
        if (!isset(DiscoveryCatalog::MISSIONS[$mission])) {
            throw $this->createNotFoundException();
        }
        $this->checkToken($request, 'discovery-'.$action.'-'.$mission);
        $guide->changeMission($this->account(), $mission, $action === 'ignore');

        return $this->redirectToRoute($request->request->getString('origin') === 'dashboard' ? 'app_dashboard' : 'app_discovery');
    }

    #[Route('/visibilite/{visibility}', name: 'app_discovery_visibility', requirements: ['visibility' => 'hide|show'], methods: ['POST'])]
    public function visibility(string $visibility, Request $request, DiscoveryGuide $guide): Response
    {
        $this->checkToken($request, 'discovery-'.$visibility);
        $guide->changeVisibility($this->account(), $visibility === 'hide');
        $route = match ($request->request->getString('origin')) {
            'dashboard' => 'app_dashboard',
            'account' => 'app_account',
            default => 'app_discovery',
        };

        if ($route === 'app_account') {
            return $this->redirect($this->generateUrl('app_account', ['tab' => 'preferences']).'#discovery-settings');
        }

        return $this->redirectToRoute($route);
    }

    #[Route('/terminer', name: 'app_discovery_finish', methods: ['POST'])]
    public function finish(Request $request, DiscoveryGuide $guide): Response
    {
        $this->checkToken($request, 'discovery-finish');
        $guide->finish($this->account());

        return $this->redirectToRoute('app_discovery');
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function checkToken(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }
}
