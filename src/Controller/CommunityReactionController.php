<?php

declare(strict_types=1);

namespace App\Controller;

use App\Community\CommunityReactionType;
use App\Entity\CommunityPublication;
use App\Entity\User;
use App\Repository\CommunityPublicationRepository;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityPublicationProjection;
use App\Service\Community\CommunityPublicationService;
use App\Service\Community\CommunityReactionView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[Route('/community/publications/{id}/reactions', requirements: ['id' => '[1-9][0-9]{0,9}'])]
final class CommunityReactionController extends AbstractController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private readonly CommunityAccessPolicy $access,
        private readonly CommunityPublicationProjection $projection,
        private readonly CommunityReactionView $reactions,
        private readonly CommunityPublicationRepository $publications,
    ) {
    }

    #[Route('', name: 'app_community_reaction_details', methods: ['GET'])]
    public function details(int $id, Request $request): Response
    {
        $viewer = $this->getUser();
        $publication = $this->publications->find($id);
        if (!$this->isVisible($viewer, $publication) || !$viewer instanceof User || $publication === null) {
            return $this->unavailable();
        }

        $type = $request->query->getString('type');
        if ($type !== '') {
            $reactionType = CommunityReactionType::tryFrom($type);
            if ($reactionType === null) {
                return $this->unavailable();
            }

            return $this->render('community/_reaction_participants.html.twig', $this->reactions->participants(
                $viewer, $publication, $reactionType, max(0, $request->query->getInt('after')),
            ) + ['id' => $id, 'type' => $type], new Response(headers: self::HEADERS));
        }

        $groups = [];
        foreach ($this->reactions->summaries($viewer, [$id])[$id]['buttons'] as $button) {
            if ($button['count'] === 0) {
                continue;
            }
            $groups[] = $button + $this->reactions->participants($viewer, $publication, CommunityReactionType::from($button['type']), 0);
        }

        return $this->render('community/_reaction_details.html.twig', ['id' => $id, 'groups' => $groups], new Response(headers: self::HEADERS));
    }

    #[Route('', name: 'app_community_reaction_update', methods: ['POST'])]
    public function update(int $id, Request $request, CommunityPublicationService $service): Response
    {
        $viewer = $this->getUser();
        $publication = $this->publications->find($id);
        if (!$viewer instanceof User || $publication === null || !$this->access->canReact($viewer, $publication)) {
            return $this->unavailable();
        }
        if (!$this->isCsrfTokenValid('community-reaction-'.$id, $request->request->getString('_token'))) {
            return new Response(status: 403, headers: self::HEADERS);
        }
        $type = CommunityReactionType::tryFrom($request->request->getString('type'));
        $enabled = $request->request->getString('enabled');
        if ($type === null || !in_array($enabled, ['0', '1'], true)) {
            return new Response(status: 422, headers: self::HEADERS);
        }
        try {
            $service->setReaction($viewer, $publication, $type, $enabled === '1');
        } catch (AccessDeniedException) {
            return $this->unavailable();
        }
        if (!$this->isVisible($viewer, $publication)) {
            return $this->unavailable();
        }

        return $this->render('community/_reaction_controls.html.twig', [
            'id' => $id,
            'canReact' => true,
            'summary' => $this->reactions->summaries($viewer, [$id])[$id],
        ], new Response(headers: self::HEADERS));
    }

    private function isVisible(?object $viewer, ?CommunityPublication $publication): bool
    {
        return $viewer instanceof User && $publication !== null && $this->access->canRead($viewer, $publication)
            && $this->projection->forPublications([$publication]) !== [];
    }

    private function unavailable(): Response
    {
        return new Response(status: 404, headers: self::HEADERS);
    }
}
