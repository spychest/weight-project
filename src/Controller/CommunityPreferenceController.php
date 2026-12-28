<?php

declare(strict_types=1);

namespace App\Controller;

use App\Community\CommunityPreference;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CommunityPreferenceController extends AbstractController
{
    #[Route('/account/community/preferences', name: 'app_account_community_preference', methods: ['POST'])]
    public function update(Request $request, EntityManagerInterface $entityManager): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $preference = CommunityPreference::tryFrom($request->request->getString('preference'));
        if ($preference === null || !$this->isCsrfTokenValid('community-preference-'.$preference->value, $request->request->getString('_token'))) {
            return $this->respond($request, 'Actualise la page puis réessaie.', Response::HTTP_FORBIDDEN);
        }

        $submittedValue = $request->request->getString('value', '0');
        if (!in_array($submittedValue, ['0', '1'], true)) {
            return $this->respond($request, 'Cette valeur de préférence est invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $enabled = $submittedValue === '1';

        return $entityManager->getConnection()->transactional(function () use ($request, $entityManager, $user, $preference, $enabled): Response {
            $entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
            $preferences = $user->getCommunityPreferences();
            if ($preference === CommunityPreference::Enabled && $enabled && $user->isCommunityAccessRestricted()) {
                return $this->respond($request, 'Ton accès à la communauté est restreint.', Response::HTTP_FORBIDDEN);
            }
            if ($user->isSuspended() || ($preference !== CommunityPreference::Enabled && !$preferences->isEnabled(CommunityPreference::Enabled))) {
                return $this->respond($request, 'L’espace communautaire doit être actif.', Response::HTTP_FORBIDDEN);
            }
            if ($preference === CommunityPreference::Enabled && !$enabled && $request->request->getString('confirmDisable') !== '1') {
                return $this->respond($request, 'Confirme la désactivation de l’espace communautaire.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $preferences->set($preference, $enabled);
            $entityManager->flush();
            if (($preference === CommunityPreference::Enabled && !$enabled)
                || ($preference === CommunityPreference::NeverSuggestSharing && $enabled)) {
                $entityManager->getConnection()->update('achievement_unlock', ['pending_share_suggestion' => 0], ['user_id' => $user->getId()]);
            }

            return $this->respond($request, 'Ta préférence communautaire a été enregistrée.', Response::HTTP_OK, $preferences->isEnabled($preference));
        });
    }

    private function respond(Request $request, string $message, int $status, ?bool $value = null): Response
    {
        if ($request->getPreferredFormat() === 'json') {
            return $this->json(['message' => $message, 'value' => $value], $status, ['Cache-Control' => 'no-store']);
        }

        $this->addFlash($status === Response::HTTP_OK ? 'success' : 'community-preference-error', $message);

        return $this->redirect($this->generateUrl('app_account', ['tab' => 'preferences']).'#community-settings', Response::HTTP_SEE_OTHER);
    }
}
