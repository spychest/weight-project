<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Community\CommunityBlocking;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CommunityBlockController extends AbstractController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    #[Route('/community/profile/{id}/block', name: 'app_community_block', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function block(int $id, Request $request, CommunityBlocking $blocking): Response
    {
        $actor = $this->getUser();
        if (!$actor instanceof User || !$this->isConfirmed($request, 'community-block-'.$id)) {
            return new Response(status: 404, headers: self::HEADERS);
        }
        try {
            $blocking->block($actor, $id);
        } catch (AccessDeniedException) {
            return new Response(status: 404, headers: self::HEADERS);
        }

        return new RedirectResponse($this->generateUrl('app_community_wall'), Response::HTTP_SEE_OTHER, self::HEADERS);
    }

    #[Route('/account/community/blocked/{id}/unblock', name: 'app_account_community_unblock', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function unblock(int $id, Request $request, CommunityBlocking $blocking): Response
    {
        $actor = $this->getUser();
        if (!$actor instanceof User || !$this->isConfirmed($request, 'community-unblock-'.$id)) {
            return new Response(status: 404, headers: self::HEADERS);
        }
        $blocking->unblock($actor, $id);

        return new RedirectResponse($this->generateUrl('app_account', ['tab' => 'preferences']).'#community-blocked-members',
            Response::HTTP_SEE_OTHER, self::HEADERS);
    }

    private function isConfirmed(Request $request, string $tokenId): bool
    {
        return $request->request->getString('confirmBlock') === '1'
            && $this->isCsrfTokenValid($tokenId, $request->request->getString('_token'));
    }
}
