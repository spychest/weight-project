<?php

namespace App\Controller;

use App\Service\CurrentUserProfileProvider;
use App\Service\Dashboard\DashboardService;
use App\Service\Achievement\AchievementView;
use App\Service\Discovery\DiscoveryGuide;
use App\Service\Community\CommunityAccessPolicy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function home(): Response
    {
        if ($this->getUser() !== null) { return $this->redirectToRoute('app_dashboard'); }
        return $this->render('home/index.html.twig');
    }

    #[Route('/dashboard', name: 'app_dashboard')]
    public function index(
        DashboardService $dashboardService,
        CurrentUserProfileProvider $currentUserProfileProvider,
        AchievementView $achievementView,
        DiscoveryGuide $discoveryGuide,
        CommunityAccessPolicy $communityAccess,
        Request $request,
    ): Response {
        $profile = $currentUserProfileProvider->getProfile();

        if ($profile === null) {
            return $this->redirectToRoute('app_profile_new');
        }

        $session = $request->getSession();
        $suggestions = $session instanceof FlashBagAwareSessionInterface ? $session->getFlashBag()->get('community_goal_suggestion') : [];
        return $this->render('dashboard/index.html.twig', [
            'dashboard' => $dashboardService->getDashboardForProfile($profile),
            'recentAchievements' => $profile->getUser() !== null ? $achievementView->recent($profile->getUser()) : [],
            'discoveryGuide' => $profile->getUser() !== null ? $discoveryGuide->view($profile->getUser(), dashboard: true) : null,
            'communityGoalSuggestions' => $profile->getUser() !== null && $communityAccess->canSuggestSharing($profile->getUser()) ? $suggestions : [],
        ]);
    }
}
