<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Community\CommunityAvatarProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class NavigationAvatarController extends AbstractController
{
    #[Route('/account/avatar', name: 'app_navigation_avatar', methods: ['GET'])]
    public function show(CommunityAvatarProvider $avatars): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];
        $user = $this->getUser();
        $profile = $user instanceof User ? $user->getProfile() : null;
        $image = $profile === null ? null : $avatars->load($profile);
        if ($image === null) {
            return new Response(status: Response::HTTP_NOT_FOUND, headers: $headers);
        }

        return new Response($image['content'], headers: $headers + [
            'Content-Type' => $image['mime'],
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
