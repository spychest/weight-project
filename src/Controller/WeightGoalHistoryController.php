<?php

declare(strict_types=1);

namespace App\Controller;

use App\Community\CommunityPublicationType;
use App\Entity\User;
use App\Repository\WeightGoalHistoryRepository;
use App\Service\Community\CommunityPublicationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class WeightGoalHistoryController extends AbstractController
{
    #[Route('/weight/goals', name: 'app_weight_goal_history', methods: ['GET'])]
    public function index(WeightGoalHistoryRepository $history, CommunityPublicationService $publications): Response
    {
        $owner = $this->getUser();
        if (!$owner instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $items = [];
        foreach ($history->achievedForOwner($owner) as $goal) {
            $type = $goal->isIntermediate() ? CommunityPublicationType::Milestone : CommunityPublicationType::FinalGoal;
            $items[] = [
                'label' => $goal->isIntermediate() ? 'Objectif intermédiaire' : 'Objectif final',
                'target' => $goal->getTargetWeight(),
                'date' => $goal->getAchievedAt(),
                'type' => $type->value,
                'key' => $goal->getId(),
                'share' => $publications->preview($owner, $type, $goal->getId()),
            ];
        }

        return $this->render('weight_entry/goals.html.twig', ['goals' => $items], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
