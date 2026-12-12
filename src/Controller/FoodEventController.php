<?php

namespace App\Controller;

use App\Entity\FavoriteMeal;
use App\Entity\FoodEvent;
use App\Form\FoodEventType;
use App\Pagination\PaginatedResult;
use App\Repository\FavoriteMealRepository;
use App\Repository\FoodEventRepository;
use App\Service\CurrentUserProfileProvider;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Achievement\AchievementService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FoodEventController extends AbstractController
{
    #[Route('/food/new', name: 'app_food_new')]
    #[Route('/food/new/{id}', name: 'app_food_edit')]
    public function createOrEdit(
        Request $request,
        EntityManagerInterface $entityManager,
        AchievementService $achievementService,
        CurrentUserProfileProvider $currentUserProfileProvider,
        FavoriteMealRepository $favoriteMealRepository,
        ?FoodEvent $foodEvent = null,
    ): Response {
        $isEditMode = $foodEvent !== null;
        if ($isEditMode && !$currentUserProfileProvider->ownsProfile($foodEvent->getProfile())) {
            throw $this->createNotFoundException();
        }

        if ($foodEvent === null) {
            $foodEvent = new FoodEvent();

            $foodEvent
                ->setProfile($currentUserProfileProvider->getRequiredProfile())
                ->setEatenAt(new \DateTimeImmutable());
        }

        $profile = $currentUserProfileProvider->getRequiredProfile();
        $form = $this->createForm(FoodEventType::class, $foodEvent, [
            'favorite_meals' => $favoriteMealRepository->findForProfile($profile),
        ]);

        if (!$isEditMode) {
            $achievementService->addSubmissionKey($form);
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($form->get('saveAsFavorite')->getData() === true) {
                $favoriteMealName = trim((string) $form->get('favoriteMealName')->getData());
                if ($favoriteMealName === '') {
                    $favoriteMealName = mb_strimwidth((string) $foodEvent->getDescription(), 0, 80, '…');
                }

                $entityManager->persist(
                    (new FavoriteMeal())
                        ->setProfile($profile)
                        ->setName($favoriteMealName)
                        ->setDescription((string) $foodEvent->getDescription()),
                );
            }

            $entityManager->persist($foodEvent);
            $achievementService->save(
                $foodEvent->getProfile()?->getUser(),
                $form->get('saveAsFavorite')->getData() === true ? ['favorite-meal'] : [],
                $isEditMode ? null : 'meals',
                $foodEvent->getId(...),
                $foodEvent->getEatenAt(),
                submissionKey: $achievementService->submissionKey($form),
            );

            if ($isEditMode) {
                return $this->redirectToRoute('app_food_index');
            }

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('food_event/new.html.twig', [
            'form' => $form,
            'editMod' => $isEditMode,
        ]);
    }

    #[Route('/food/show/{id}', name: 'app_food_show')]
    public function show(FoodEvent $foodEvent, CurrentUserProfileProvider $currentUserProfileProvider): Response
    {
        if (!$currentUserProfileProvider->ownsProfile($foodEvent->getProfile())) {
            throw $this->createNotFoundException();
        }

        return $this->render('food_event/show.html.twig', [
            'foodEvent' => $foodEvent,
        ]);
    }

    #[Route('/food', name: 'app_food_index')]
    public function index(Request $request, FoodEventRepository $foodEventRepository, CurrentUserProfileProvider $currentUserProfileProvider): Response
    {
        $pagination = $foodEventRepository->paginateAllForProfileFromNewest(
            $currentUserProfileProvider->getRequiredProfile(),
            $request->query->getInt('page', 1),
            PaginatedResult::DEFAULT_ITEMS_PER_PAGE,
        );

        return $this->render('food_event/index.html.twig', [
            'foodEvents' => $pagination->items,
            'pagination' => $pagination,
        ]);
    }
}
