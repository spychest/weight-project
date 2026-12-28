<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\CommunityPublicationRepository;
use App\Service\Community\CommunityNotifications;
use App\Service\Community\CommunityPublicationProjection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CommunityNotificationController extends AbstractController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    #[Route('/notifications', name: 'app_community_notifications', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        CommunityNotifications $notifications,
        CommunityPublicationRepository $publications,
        CommunityPublicationProjection $projection,
    ): Response {
        $viewer = $this->getUser();
        if (!$viewer instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('community-notifications', $request->request->getString('_token'))) {
                return new Response(status: 403, headers: self::HEADERS);
            }
            $id = $request->request->getInt('id');
            $action = $request->request->getString('action');
            match (true) {
                $action === 'read' && $id > 0 => $notifications->markRead($viewer, $id),
                $action === 'read_all' => $notifications->markRead($viewer, null),
                $action === 'delete' && $id > 0 => $notifications->deleteOrdinary($viewer, $id),
                $action === 'delete_all' && $request->request->getString('confirmed') === '1' => $notifications->deleteOrdinary($viewer, null),
                default => null,
            };

            return new RedirectResponse($this->generateUrl('app_community_notifications'), 303, self::HEADERS);
        }

        $page = $notifications->page($viewer, max(0, $request->query->getInt('before')));
        $publicationIds = array_map('intval', array_values(array_filter(array_column($page['items'], 'publication_id'))));
        $sources = $publicationIds === [] ? [] : $projection->forPublications($publications->findByIdsWithAuthors($publicationIds));

        return $this->render('community/notifications.html.twig', $page + ['accessibleSources' => $sources], new Response(headers: self::HEADERS));
    }
}
