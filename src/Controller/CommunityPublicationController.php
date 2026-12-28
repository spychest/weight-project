<?php

declare(strict_types=1);

namespace App\Controller;

use App\Community\CommunityPublicationType;
use App\Entity\User;
use App\Repository\CommunityPublicationRepository;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityPublicationProjection;
use App\Service\Community\CommunityPublicationService;
use App\Service\Community\CommunityFeed;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[Route('/community/publications')]
final class CommunityPublicationController extends AbstractController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    #[Route('/source/{type}/{sourceKey}', name: 'app_community_publication_preview', methods: ['GET'])]
    #[Route('/source/{type}/{sourceKey}', name: 'app_community_publication_confirm', methods: ['POST'])]
    public function share(
        Request $request,
        string $type,
        string $sourceKey,
        CommunityPublicationService $service,
    ): Response {
        $author = $this->getUser();
        $publicationType = CommunityPublicationType::tryFrom($type);
        if (!$author instanceof User || $publicationType === null) {
            return $this->unavailable();
        }
        $tokenId = 'community-share-'.$author->getId().'-'.$type.'-'.$sourceKey;
        try {
            if ($request->isMethod('POST')) {
                if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
                    return $this->json(['state' => 'unavailable'], 403, self::HEADERS);
                }
                if ($request->request->getString('confirmed') !== '1') {
                    return $this->json(['message' => 'Confirme explicitement le partage.'], 422, self::HEADERS);
                }
                $service->confirmManual($author, $publicationType, $sourceKey, confirmed: true);
            }
            $preview = $service->preview($author, $publicationType, $sourceKey);
        } catch (\InvalidArgumentException|AccessDeniedException) {
            return $this->unavailable();
        }
        if ($preview['state'] === 'unavailable') {
            return $this->unavailable();
        }
        if ($preview['state'] === 'share') {
            $preview['_token'] = $this->container->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
        }
        if ($preview['publicationId'] !== null) {
            $preview['url'] = $this->generateUrl('app_community_publication_show', ['id' => $preview['publicationId']]);
        }
        if ($request->query->getString('format') === 'html') {
            if ($preview['publicationId'] !== null) {
                return new RedirectResponse($preview['url'].'?format=html', Response::HTTP_SEE_OTHER, self::HEADERS);
            }

            $template = $publicationType === CommunityPublicationType::Recipe ? 'community/recipe_share.html.twig' : 'community/goal_share.html.twig';
            return $this->render($template, [
                'sourceKey' => $sourceKey,
                'publicationType' => $publicationType->value,
                'returnRoute' => $publicationType === CommunityPublicationType::Achievement ? 'app_achievements' : 'app_weight_goal_history',
                'preview' => $preview,
            ], new Response(headers: self::HEADERS));
        }

        return $this->json($preview, headers: self::HEADERS);
    }

    #[Route('/{id}', name: 'app_community_publication_show', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    #[Route('/{id}/withdraw', name: 'app_community_publication_withdraw', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function publication(
        int $id,
        Request $request,
        CommunityPublicationRepository $publications,
        CommunityPublicationProjection $projection,
        CommunityAccessPolicy $access,
        CommunityPublicationService $service,
        CommunityFeed $feed,
    ): Response {
        $html = $request->query->getString('format') === 'html';
        $viewer = $this->getUser();
        $publication = $publications->find($id);
        if (!$viewer instanceof User || $publication === null) {
            return $this->unavailable($html);
        }
        $tokenId = 'community-withdraw-'.$viewer->getId().'-'.$id;
        if ($request->isMethod('POST')) {
            if (!$access->canWithdraw($viewer, $publication)) {
                return $this->unavailable($html);
            }
            if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
                return $this->json(['state' => 'unavailable'], 403, self::HEADERS);
            }
            if ($request->request->getString('confirmed') !== '1') {
                return $this->json(['message' => 'Confirme explicitement le retrait.'], 422, self::HEADERS);
            }
            try {
                $service->withdraw($viewer, $publication, confirmed: true);
            } catch (AccessDeniedException) {
                return $this->unavailable($html);
            }

            if ($html && $request->query->getString('returnTo') === 'wall') {
                return new RedirectResponse($this->generateUrl('app_community_wall'), Response::HTTP_SEE_OTHER, self::HEADERS);
            }
            if ($html && $request->query->getString('returnTo') === 'profile') {
                return new RedirectResponse($this->generateUrl('app_community_profile', ['id' => $viewer->getId()]), Response::HTTP_SEE_OTHER, self::HEADERS);
            }
            if ($request->query->getString('format') === 'html' && $publication->getType() === CommunityPublicationType::Recipe) {
                return new RedirectResponse($this->generateUrl('app_recipe_show', ['id' => $publication->getSourceKey()]), Response::HTTP_SEE_OTHER, self::HEADERS);
            }
            if ($request->query->getString('format') === 'html') {
                $returnRoute = match (true) {
                    $publication->getType() !== CommunityPublicationType::Achievement => 'app_weight_goal_history',
                    $viewer->getAchievementMode() === 'hidden' => 'app_account',
                    default => 'app_achievements',
                };
                return new RedirectResponse($this->generateUrl($returnRoute), Response::HTTP_SEE_OTHER, self::HEADERS);
            }

            return $this->json(['state' => 'already_shared'], headers: self::HEADERS);
        }

        $item = $access->canRead($viewer, $publication) ? ($projection->forPublications([$publication])[$id] ?? null) : null;
        if ($item === null) {
            return $this->unavailable($html);
        }
        if ($html) {
            return $this->render('community/publication.html.twig', [
                'publication' => $feed->withReactions($viewer, [$feed->card($viewer, $publication, $item)])[0],
            ], new Response(headers: self::HEADERS));
        }
        if ($access->canWithdraw($viewer, $publication)) {
            $item['withdrawToken'] = $this->container->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
        }

        return $this->json($item, headers: self::HEADERS);
    }

    private function unavailable(bool $html = false): Response
    {
        if ($html) {
            return $this->render('community/_unavailable.html.twig', ['message' => 'Cette publication n’est plus accessible.'], new Response(status: 404, headers: self::HEADERS));
        }

        return $this->json(['state' => 'unavailable'], 404, self::HEADERS);
    }
}
