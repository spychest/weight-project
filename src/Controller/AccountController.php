<?php

namespace App\Controller;

use App\Entity\User;
use App\Community\CommunityPreference;
use App\Community\CommunityPublicationOrigin;
use App\Service\Achievement\AchievementService;
use App\Service\Achievement\AchievementBackup;
use App\Service\Community\CommunityBlocking;
use App\Service\Community\CommunityAccountDeletion;
use App\Service\Discovery\DiscoveryGuide;
use App\Service\ReleaseHistory;
use App\Form\ChangeEmailType;
use App\Form\ChangePasswordType;
use App\Form\DeleteAccountType;
use App\Form\ImportProfileDataType;
use App\Form\NotificationPreferenceType;
use App\Form\ThemePreferenceType;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\CurrentUserProfileProvider;
use App\Service\ProfileDataBackupService;
use App\Service\Notification\WebPushNotificationSender;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class AccountController extends AbstractController
{
    #[Route('/account', name: 'app_account')]
    public function index(Request $request, UserPasswordHasherInterface $passwordHasher, UserRepository $userRepository, EntityManagerInterface $entityManager, TokenStorageInterface $tokenStorage, CurrentUserProfileProvider $currentUserProfileProvider, ProfileDataBackupService $profileDataBackupService, WebPushNotificationSender $webPushNotificationSender, AchievementService $achievementService, DiscoveryGuide $discoveryGuide, ReleaseHistory $releaseHistory, CommunityBlocking $communityBlocking, CommunityAccountDeletion $accountDeletion): Response
    {
        $authenticatedUser = $this->getUser();

        if (!$authenticatedUser instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $googleIdentityIsLinked = $authenticatedUser->getIdentities()->exists(
            static fn (int $index, $identity): bool => $identity->getProvider() === 'google',
        );

        $accountHasPassword = $authenticatedUser->getPassword() !== null;
        $activeTab = $request->query->getString('tab');
        if (!in_array($activeTab, ['general', 'preferences', 'security', 'data', 'application'], true)) {
            $activeTab = 'general';
        }
        $preferencesUrl = $this->generateUrl('app_account', ['tab' => 'preferences']);
        $expectsJson = $request->getPreferredFormat() === 'json';
        $changeEmailForm = $this->createForm(ChangeEmailType::class, null, [
            'password_confirmation_required' => $accountHasPassword,
            'action' => $this->generateUrl('app_account', ['tab' => 'security']).'#email-settings',
        ]);
        $changePasswordForm = $this->createForm(ChangePasswordType::class, null, [
            'current_password_required' => $accountHasPassword,
            'action' => $this->generateUrl('app_account', ['tab' => 'security']).'#password-settings',
        ]);
        $deleteAccountForm = $this->createForm(DeleteAccountType::class, null, [
            'password_confirmation_required' => $accountHasPassword,
            'action' => $this->generateUrl('app_account').'#danger-zone',
        ]);
        $importProfileDataForm = $this->createForm(ImportProfileDataType::class, null, [
            'action' => $this->generateUrl('app_account', ['tab' => 'data']).'#profile-data',
        ]);
        $themePreferenceForm = $this->createForm(ThemePreferenceType::class, [
            'darkModeEnabled' => $authenticatedUser->isDarkModeEnabled(),
        ], [
            'action' => $preferencesUrl.'#appearance-settings',
        ]);
        $notificationPreferenceForm = $this->createForm(NotificationPreferenceType::class, [
            'notificationsEnabled' => $authenticatedUser->isNotificationsEnabled(),
            'notificationFrequency' => $authenticatedUser->getNotificationFrequency(),
        ], [
            'action' => $preferencesUrl.'#notification-settings',
        ]);

        $changeEmailForm->handleRequest($request);
        $changePasswordForm->handleRequest($request);
        $deleteAccountForm->handleRequest($request);
        $importProfileDataForm->handleRequest($request);
        $themePreferenceForm->handleRequest($request);
        $notificationPreferenceForm->handleRequest($request);

        if ($notificationPreferenceForm->isSubmitted() && $notificationPreferenceForm->isValid()
            && ($notificationPreferenceForm->getData()['notificationsEnabled'] ?? false)
            && !$authenticatedUser->isNotificationsEnabled()
            && (!$webPushNotificationSender->isConfigured() || $authenticatedUser->getPushSubscriptions()->isEmpty())) {
            $notificationPreferenceForm->addError(new FormError('Autorise les notifications sur cet appareil avant d’activer les rappels.'));
        }

        if ($notificationPreferenceForm->isSubmitted() && $notificationPreferenceForm->isValid()) {
            $notificationPreferenceData = $notificationPreferenceForm->getData();
            $authenticatedUser
                ->setNotificationsEnabled((bool) ($notificationPreferenceData['notificationsEnabled'] ?? false))
                ->setNotificationFrequency((string) ($notificationPreferenceData['notificationFrequency'] ?? 'weekly'));
            if (!$authenticatedUser->isNotificationsEnabled()) {
                foreach ($authenticatedUser->getPushSubscriptions() as $pushSubscription) {
                    $entityManager->remove($pushSubscription);
                }
            }
            $achievementService->save($authenticatedUser, $authenticatedUser->isNotificationsEnabled()
                && !$authenticatedUser->getPushSubscriptions()->isEmpty() ? ['reminders'] : [], communityOrigin: CommunityPublicationOrigin::PreferenceChange);
            $message = $authenticatedUser->isNotificationsEnabled()
                ? 'Tes préférences de rappel ont été enregistrées.'
                : 'Tes rappels ont été désactivés.';
            if ($expectsJson) {
                return $this->json([
                    'message' => $message,
                    'notificationsEnabled' => $authenticatedUser->isNotificationsEnabled(),
                    'notificationFrequency' => $authenticatedUser->getNotificationFrequency(),
                ]);
            }
            $this->addFlash('success', $message);

            return $this->redirect($preferencesUrl.'#notification-settings');
        }

        if ($themePreferenceForm->isSubmitted() && $themePreferenceForm->isValid()) {
            $themePreferenceData = $themePreferenceForm->getData();
            $authenticatedUser->setDarkModeEnabled((bool) ($themePreferenceData['darkModeEnabled'] ?? false));
            $achievementService->save($authenticatedUser, $authenticatedUser->isDarkModeEnabled() ? ['dark-mode'] : [], communityOrigin: CommunityPublicationOrigin::PreferenceChange);
            if ($expectsJson) {
                return $this->json([
                    'message' => 'Ton apparence a été mise à jour.',
                    'darkModeEnabled' => $authenticatedUser->isDarkModeEnabled(),
                ]);
            }
            $this->addFlash('success', 'Ton apparence a été mise à jour.');
            return $this->redirect($preferencesUrl.'#appearance-settings');
        }

        foreach ([$themePreferenceForm, $notificationPreferenceForm] as $preferenceForm) {
            if ($preferenceForm->isSubmitted() && $expectsJson) {
                $errors = [];
                foreach ($preferenceForm->getErrors(true) as $error) {
                    $errors[] = $error->getMessage();
                }

                return $this->json(['message' => implode(' ', $errors)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        if ($changeEmailForm->isSubmitted() && $changeEmailForm->isValid()) {
            $currentPassword = (string) $changeEmailForm->get('currentPassword')->getData();
            $newEmail = (string) $changeEmailForm->get('newEmail')->getData();
            if ($accountHasPassword && !$passwordHasher->isPasswordValid($authenticatedUser, $currentPassword)) {
                $changeEmailForm->get('currentPassword')->addError(new FormError('Le mot de passe actuel est incorrect.'));
            } elseif (($existingUser = $userRepository->findOneByEmail($newEmail)) !== null && $existingUser !== $authenticatedUser) {
                $changeEmailForm->get('newEmail')->addError(new FormError('Cette adresse e-mail est déjà utilisée.'));
            } else {
                $authenticatedUser->setEmail($newEmail);
                $entityManager->flush();
                $this->addFlash('success', 'Ton adresse e-mail a été mise à jour.');
                return $this->redirectToRoute('app_account', ['tab' => 'security']);
            }
        }

        if ($changePasswordForm->isSubmitted() && $changePasswordForm->isValid()) {
            $currentPassword = (string) $changePasswordForm->get('currentPassword')->getData();
            if ($accountHasPassword && !$passwordHasher->isPasswordValid($authenticatedUser, $currentPassword)) {
                $changePasswordForm->get('currentPassword')->addError(new FormError('Le mot de passe actuel est incorrect.'));
            } else {
                $newPassword = (string) $changePasswordForm->get('newPassword')->getData();
                $authenticatedUser->setPassword($passwordHasher->hashPassword($authenticatedUser, $newPassword));
                $entityManager->flush();
                $this->addFlash('success', 'Ton mot de passe a été mis à jour.');
                return $this->redirectToRoute('app_account', ['tab' => 'security']);
            }
        }

        if ($deleteAccountForm->isSubmitted() && $deleteAccountForm->isValid()) {
            $currentPassword = (string) $deleteAccountForm->get('currentPassword')->getData();
            if ($accountHasPassword && !$passwordHasher->isPasswordValid($authenticatedUser, $currentPassword)) {
                $deleteAccountForm->get('currentPassword')->addError(new FormError('Le mot de passe actuel est incorrect.'));
            } else {
                $accountDeletion->delete($authenticatedUser);
                $tokenStorage->setToken(null);
                $request->getSession()->invalidate();
                $response = $this->redirectToRoute('app_home');
                $response->headers->clearCookie('REMEMBERME', '/', secure: $request->isSecure());

                return $response;
            }
        }

        if ($importProfileDataForm->isSubmitted() && $importProfileDataForm->isValid()) {
            $uploadedBackupFile = $importProfileDataForm->get('backupFile')->getData();
            if ($uploadedBackupFile instanceof UploadedFile) {
                try {
                    $importedEntryCount = $profileDataBackupService->importProfile($currentUserProfileProvider->getRequiredProfile(), $uploadedBackupFile->getContent());
                    $session = $request->getSession();
                    if ($session instanceof FlashBagAwareSessionInterface) {
                        $session->getFlashBag()->get('community_goal_suggestion');
                    }
                    $this->addFlash('success', sprintf('Sauvegarde importée : %d entrée(s) restaurée(s).', $importedEntryCount));
                    return $this->redirectToRoute('app_account', ['tab' => 'data']);
                } catch (\InvalidArgumentException $exception) {
                    $importProfileDataForm->get('backupFile')->addError(new FormError($exception->getMessage()));
                }
            }
        }

        $activeTab = match (true) {
            $deleteAccountForm->isSubmitted(), $request->query->getBoolean('delete') => 'general',
            $changeEmailForm->isSubmitted(), $changePasswordForm->isSubmitted() => 'security',
            $importProfileDataForm->isSubmitted() => 'data',
            $themePreferenceForm->isSubmitted(), $notificationPreferenceForm->isSubmitted() => 'preferences',
            default => $activeTab,
        };

        return $this->render('account/index.html.twig', [
            'activeTab' => $activeTab,
            'currentVersion' => $releaseHistory->currentVersion(),
            'openDeleteDialog' => $deleteAccountForm->isSubmitted() || $request->query->getBoolean('delete'),
            'accountHasPassword' => $accountHasPassword,
            'account' => $authenticatedUser,
            'discoveryVisibility' => $discoveryGuide->visibility($authenticatedUser),
            'googleIdentityIsLinked' => $googleIdentityIsLinked,
            'changeEmailForm' => $changeEmailForm,
            'changePasswordForm' => $changePasswordForm,
            'deleteAccountForm' => $deleteAccountForm,
            'importProfileDataForm' => $importProfileDataForm,
            'themePreferenceForm' => $themePreferenceForm,
            'communityPreferences' => array_column(CommunityPreference::cases(), null, 'value'),
            'blockedCommunityMembers' => $communityBlocking->blockedMembers($authenticatedUser),
            'notificationPreferenceForm' => $notificationPreferenceForm,
            'webPushPublicKey' => $webPushNotificationSender->getPublicKey(),
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/account/data/export', name: 'app_account_data_export', methods: ['GET'])]
    public function exportData(Request $request, CurrentUserProfileProvider $currentUserProfileProvider, ProfileDataBackupService $profileDataBackupService, AchievementService $achievementService, AchievementBackup $achievementBackup): JsonResponse
    {
        $profile = $currentUserProfileProvider->getRequiredProfile();
        $backupData = $profileDataBackupService->exportProfile($profile);
        $response = new JsonResponse($backupData);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('weight-project-backup-%s.json', (new \DateTimeImmutable())->format('Y-m-d'))));
        if ($profile->getUser() !== null && $this->isCsrfTokenValid('achievement-backup-export', $request->query->getString('_achievement'))) {
            $achievementService->browserOrExportAction($profile->getUser(), 'backup-json');
            $backupData['achievements'] = $achievementBackup->export($profile->getUser());
            $response->setData($backupData);
        }

        return $response;
    }

    #[Route('/account/achievements/mode', name: 'app_achievement_mode', methods: ['POST'])]
    public function changeAchievementMode(Request $request, AchievementService $achievements): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isCsrfTokenValid('achievement-mode', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $mode = $request->request->getString('mode');
        if (!in_array($mode, ['enabled', 'silent', 'hidden'], true)) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Mode des succès invalide.');
        }
        $achievements->changeMode($user, $mode);
        if ($request->getPreferredFormat() === 'json') {
            return $this->json(['message' => 'Ta préférence de succès a été enregistrée.', 'mode' => $mode]);
        }
        $this->addFlash('success', 'Ta préférence de succès a été enregistrée.');

        return $this->redirect($this->generateUrl('app_account', ['tab' => 'preferences']).'#achievement-settings');
    }
}
