<?php

namespace App\Controller;

use App\Entity\Profile;
use App\Entity\User;
use App\Form\ProfileType;
use App\Service\Achievement\AchievementService;
use App\Service\Community\CommunityModeration;
use App\Service\CurrentUserProfileProvider;
use App\Service\Milestone\WeightGoalTracker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class ProfileController extends AbstractController
{
    #[Route('/profile/new', name: 'app_profile_new')]
    public function create(
        Request $request,
        EntityManagerInterface $entityManager,
        SluggerInterface $slugger,
        AchievementService $achievementService,
        WeightGoalTracker $goalTracker,
    ): Response {
        $authenticatedUser = $this->getUser();
        if (!$authenticatedUser instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if ($authenticatedUser->getProfile() !== null) {
            return $this->redirectToRoute('app_dashboard');
        }

        $profile = new Profile();
        $profile->setUser($authenticatedUser);
        foreach ($authenticatedUser->getIdentities() as $identity) {
            if ($identity->getProvider() === 'google' && $identity->getProviderAvatarUrl() !== null) {
                $profile->setGoogleAvatarUrl($identity->getProviderAvatarUrl());
                break;
            }
        }

        $form = $this->createForm(ProfileType::class, $profile);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->saveUploadedAvatar($profile, $form->get('avatar')->getData(), $slugger);
            $entityManager->persist($profile);
            $achievementService->save($authenticatedUser, $achievementService->profileConditions(
                $profile, false, $profile->getAvatarFilename() !== null, false,
            ), afterSave: fn () => $this->saveFinalGoal($goalTracker, $profile, $entityManager));

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('profile/new.html.twig', [
            'form' => $form,
            'editMode' => false,
            'profile' => $profile,
        ]);
    }

    #[Route('/profile/edit', name: 'app_profile_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        CurrentUserProfileProvider $currentUserProfileProvider,
        EntityManagerInterface $entityManager,
        SluggerInterface $slugger,
        AchievementService $achievementService,
        WeightGoalTracker $goalTracker,
        CommunityModeration $moderation,
        EventDispatcherInterface $events,
    ): Response {
        $profile = $currentUserProfileProvider->getRequiredProfile();
        $previousName = $profile->getDisplayName();
        $previousGoal = [$profile->getStartingWeight(), $profile->getTargetWeight()];
        $form = $this->createForm(ProfileType::class, $profile);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $nameRestrictionEnded = null;
            $this->removeCustomAvatarWhenRequested(
                $profile,
                (bool) $form->get('removeAvatar')->getData(),
            );
            $this->saveUploadedAvatar($profile, $form->get('avatar')->getData(), $slugger);
            $achievementService->save($profile->getUser(), $achievementService->profileConditions(
                $profile,
                $previousName !== $profile->getDisplayName(),
                $form->get('avatar')->getData() instanceof UploadedFile,
                $previousGoal !== [$profile->getStartingWeight(), $profile->getTargetWeight()],
            ), afterSave: function () use ($profile, $moderation, $goalTracker, $entityManager, &$nameRestrictionEnded): void {
                $this->saveFinalGoal($goalTracker, $profile, $entityManager);
                $memberId = $profile->getUser()?->getId();
                if ($memberId !== null) {
                    $nameRestrictionEnded = $moderation->acceptChangedName($memberId, $profile->getDisplayName());
                }
            });
            if ($nameRestrictionEnded !== null) {
                $events->dispatch($nameRestrictionEnded);
            }
            $this->addFlash('success', 'Ton profil a été mis à jour.');

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('profile/new.html.twig', [
            'form' => $form,
            'editMode' => true,
            'profile' => $profile,
        ]);
    }

    private function saveFinalGoal(WeightGoalTracker $goalTracker, Profile $profile, EntityManagerInterface $entityManager): void
    {
        $goalTracker->synchronizeFinalGoal($profile);
        $entityManager->flush();
    }

    private function saveUploadedAvatar(
        Profile $profile,
        ?UploadedFile $uploadedAvatar,
        SluggerInterface $slugger,
    ): void {
        if (!$uploadedAvatar instanceof UploadedFile) {
            return;
        }

        $avatarDirectory = $this->getAvatarDirectory();
        $filesystem = new Filesystem();
        $filesystem->mkdir($avatarDirectory);
        $previousAvatarFilename = $profile->getAvatarFilename();
        $safeDisplayName = strtolower($slugger->slug($profile->getDisplayName())->toString()) ?: 'profil';
        $newAvatarFilename = sprintf(
            '%s-%s.%s',
            $safeDisplayName,
            bin2hex(random_bytes(6)),
            $uploadedAvatar->guessExtension() ?: 'jpg',
        );
        $uploadedAvatar->move($avatarDirectory, $newAvatarFilename);
        $profile->setAvatarFilename($newAvatarFilename);

        if ($previousAvatarFilename !== null) {
            $filesystem->remove($avatarDirectory.DIRECTORY_SEPARATOR.$previousAvatarFilename);
        }
    }

    private function removeCustomAvatarWhenRequested(Profile $profile, bool $removeAvatar): void
    {
        if (!$removeAvatar || $profile->getAvatarFilename() === null) {
            return;
        }

        (new Filesystem())->remove(
            $this->getAvatarDirectory().DIRECTORY_SEPARATOR.$profile->getAvatarFilename(),
        );
        $profile->setAvatarFilename(null);
    }

    private function getAvatarDirectory(): string
    {
        return (string) $this->getParameter('kernel.project_dir').'/public/uploads/profiles';
    }
}
