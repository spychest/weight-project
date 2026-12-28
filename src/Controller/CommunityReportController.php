<?php

declare(strict_types=1);

namespace App\Controller;

use App\Community\CommunityReportReason;
use App\Entity\User;
use App\Service\Community\CommunityReporting;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CommunityReportController extends AbstractController
{
    #[Route('/community/reports/{type}/{id}', name: 'app_community_report', requirements: ['type' => 'profile|publication', 'id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function report(string $type, int $id, Request $request, CommunityReporting $reporting): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $reporter = $this->getUser();
        if (!$reporter instanceof User || !$this->isCsrfTokenValid('community-report-'.$type.'-'.$id, $request->request->getString('_token'))) {
            return new Response(status: 403, headers: $headers);
        }
        $reason = CommunityReportReason::tryFrom($request->request->getString('reason'));
        if ($reason === null || !$reason->appliesTo($type) || $request->request->getString('confirmReport') !== '1') {
            return new Response('Sélectionne un motif valide et confirme le signalement.', status: 422, headers: $headers);
        }
        try {
            $reporting->report($reporter, $type, $id, $reason);
        } catch (AccessDeniedException) {
            return new Response('Cet élément est indisponible.', status: 404, headers: $headers);
        }
        $this->addFlash('community-report', 'Ton signalement a été pris en compte.');
        $parameters = $type === 'publication' ? ['id' => $id, 'format' => 'html'] : ['id' => $id];

        return new RedirectResponse($this->generateUrl($type === 'publication' ? 'app_community_publication_show' : 'app_community_profile', $parameters), 303, $headers);
    }
}
