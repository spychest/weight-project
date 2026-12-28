<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityAvatarProvider;
use App\Service\Community\CommunityFeed;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/community/profile/{id}', requirements: ['id' => '[1-9][0-9]{0,9}'])]
final class CommunityProfileController extends AbstractController
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private readonly UserRepository $users,
        private readonly CommunityAccessPolicy $accessPolicy,
        private readonly CommunityAvatarProvider $avatars,
    ) {
    }

    #[Route('', name: 'app_community_profile', methods: ['GET'])]
    public function show(int $id, Request $request, CommunityFeed $feed): Response
    {
        $viewer = $this->getUser();
        $member = $this->findVisibleMember($viewer instanceof User ? $viewer : null, $id);
        if (!$viewer instanceof User || $member === null) {
            return $this->notFound();
        }
        $profile = $member->getProfile();

        $isFragment = $request->query->getBoolean('fragment');
        try {
            $page = $feed->page($viewer, $request->query->getString('before'), $member);
        } catch (\InvalidArgumentException) {
            return $this->notFound();
        }
        return $this->render(
            $isFragment ? 'community/_profile_publications.html.twig' : 'community/profile.html.twig',
            [
                'displayName' => trim($profile?->getDisplayName() ?? '') ?: 'Membre',
                'blockableMemberId' => $viewer->getId() !== $id ? $id : null,
                'avatarUrl' => !$isFragment && $profile !== null && $this->avatars->hasAvatar($profile) ? $this->generateUrl('app_community_profile_avatar', ['id' => $id]) : null,
                'publications' => $page['publications'],
                'nextUrl' => $page['nextCursor'] === null ? null : $this->generateUrl('app_community_profile', ['id' => $id, 'before' => $page['nextCursor']]),
                'emptyMessage' => 'Aucune publication à afficher.',
                'returnTo' => 'profile',
            ],
            new Response(headers: self::PRIVATE_HEADERS),
        );
    }

    #[Route('/avatar', name: 'app_community_profile_avatar', methods: ['GET'])]
    public function avatar(int $id): Response
    {
        $viewer = $this->getUser();
        $profile = $this->findVisibleMember($viewer instanceof User ? $viewer : null, $id)?->getProfile();
        $image = $profile === null ? null : $this->avatars->load($profile);
        if ($image === null) {
            return $this->notFound();
        }

        return new Response($image['content'], headers: self::PRIVATE_HEADERS + [
            'Content-Type' => $image['mime'],
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function findVisibleMember(?User $viewer, int $id): ?User
    {
        if ($viewer === null || !$this->accessPolicy->canParticipate($viewer)) {
            return null;
        }
        $member = $this->users->find($id);
        if ($member === null || !$this->accessPolicy->canViewProfile($viewer, $member)) {
            return null;
        }

        return $member;
    }

    private function notFound(): Response
    {
        return new Response('Profil introuvable.', Response::HTTP_NOT_FOUND, self::PRIVATE_HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
