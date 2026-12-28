<?php

declare(strict_types=1);

namespace App\Controller;

use App\Community\CommunityPublicationOrigin;
use App\Entity\User;
use App\Repository\RecipeRepository;
use App\Service\Achievement\AchievementService;
use App\Service\Achievement\AchievementView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AchievementController extends AbstractController
{
    #[Route('/mes-succes', name: 'app_achievements', methods: ['GET'])]
    public function index(Request $request, AchievementView $view): Response
    {
        $user = $this->account();
        if ($user->getAchievementMode() === 'hidden') {
            throw $this->createNotFoundException();
        }

        return $this->render('achievement/index.html.twig', $view->page($user, $request->query->getString('etat')));
    }

    #[Route('/account/achievements/event', name: 'app_achievement_event', methods: ['POST'])]
    public function browserEvent(Request $request, AchievementService $achievements, RecipeRepository $recipes): Response
    {
        $user = $this->account();
        $event = $request->request->getString('event');
        $recipeId = $request->request->getInt('recipeId');
        $tokenId = match ($event) {
            'discord-copy' => 'achievement-discord-'.$recipeId,
            'pwa-installed', 'pwa-detected' => 'achievement-pwa',
            default => throw $this->createNotFoundException(),
        };
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if ($event === 'discord-copy' && ($user->getProfile() === null || $recipes->find($recipeId) === null)) {
            throw $this->createNotFoundException();
        }

        $achievements->browserOrExportAction(
            $user,
            $event === 'discord-copy' ? 'discord' : 'pwa',
            $event === 'pwa-detected' ? CommunityPublicationOrigin::HistoricalBackfill : CommunityPublicationOrigin::LiveEvent,
        );

        return new Response(status: 204);
    }

    #[Route('/account/achievements/toasts', name: 'app_achievement_toasts', methods: ['POST'])]
    public function toasts(Request $request, AchievementView $view): Response
    {
        if (!$this->isCsrfTokenValid('achievement-toasts', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        return $this->json($view->consumeToasts($this->account()), headers: ['Cache-Control' => 'no-store']);
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
