<?php

namespace App\Controller;

use App\Entity\WeightEntry;
use App\Form\WeightEntryType;
use App\Pagination\PaginatedResult;
use App\Repository\WeightEntryRepository;
use App\Service\CurrentUserProfileProvider;
use App\Service\Milestone\MilestoneService;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Achievement\AchievementService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class WeightEntryController extends AbstractController
{
    #[Route('/weight/new', name: 'app_weight_new')]
    #[Route('/weight/new/{id}', name: 'app_weight_edit')]
    public function createOrEdit(
        Request $request,
        CurrentUserProfileProvider $currentUserProfileProvider,
        EntityManagerInterface $entityManager,
        AchievementService $achievementService,
        MilestoneService $milestoneService,
        ?WeightEntry $weightEntry = null,
    ): Response {
        $isEditMode = $weightEntry !== null;

        if ($isEditMode && !$currentUserProfileProvider->ownsProfile($weightEntry->getProfile())) {
            throw $this->createNotFoundException();
        }

        if ($weightEntry === null) {
            $weightEntry = new WeightEntry();
        }

        $form = $this->createForm(
            WeightEntryType::class,
            $weightEntry
        );

        if (!$isEditMode) {
            $achievementService->addSubmissionKey($form);
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$isEditMode) {
                $weightEntry->setProfile($currentUserProfileProvider->getRequiredProfile());
            }

            $profile = $weightEntry->getProfile();
            $recordedWeight = $weightEntry->getWeight();

            if ($profile === null || $recordedWeight === null) {
                throw new \LogicException('A weight entry requires a profile and a weight.');
            }

            $validatedMilestoneCount = $milestoneService->validateReachedWeightMilestones(
                $profile,
                $recordedWeight,
                $weightEntry->getMeasuredAt(),
            );

            $entityManager->persist($weightEntry);
            $achievementService->save(
                $weightEntry->getProfile()?->getUser(),
                [],
                $isEditMode ? null : 'weights',
                $weightEntry->getId(...),
                $weightEntry->getMeasuredAt(),
                $recordedWeight,
                submissionKey: $achievementService->submissionKey($form),
            );

            if ($validatedMilestoneCount > 0 && $weightEntry->getId() !== null) {
                $this->addFlash(
                    'milestone_success',
                    $validatedMilestoneCount === 1
                        ? '🎉 Félicitations ! Tu viens de franchir un jalon. Continue comme ça !'
                        : sprintf('🎉 Incroyable ! Tu viens de franchir %d jalons. Continue comme ça !', $validatedMilestoneCount),
                );
            }

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('weight_entry/new.html.twig', [
            'form' => $form,
            'editMod' => $isEditMode,
        ]);
    }

    #[Route('/weight', name: 'app_weight_index')]
    public function index(Request $request, WeightEntryRepository $weightEntryRepository, CurrentUserProfileProvider $currentUserProfileProvider): Response
    {
        $pagination = $weightEntryRepository->paginateAllForProfileFromNewest(
            $currentUserProfileProvider->getRequiredProfile(),
            $request->query->getInt('page', 1),
            PaginatedResult::DEFAULT_ITEMS_PER_PAGE,
        );

        return $this->render('weight_entry/index.html.twig', [
            'weightEntries' => $pagination->items,
            'pagination' => $pagination,
        ]);
    }

    #[Route('/weight/show/{id}', name: 'app_weight_show')]
    public function show(WeightEntry $weightEntry, CurrentUserProfileProvider $currentUserProfileProvider): Response
    {
        if (!$currentUserProfileProvider->ownsProfile($weightEntry->getProfile())) {
            throw $this->createNotFoundException();
        }

        return $this->render('weight_entry/show.html.twig', [
            'weightEntry' => $weightEntry,
        ]);
    }
}
