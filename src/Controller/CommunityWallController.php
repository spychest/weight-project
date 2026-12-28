<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityFeed;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CommunityWallController extends AbstractController
{
    private const FILTERS = [
        'recipe' => 'Recettes',
        'milestone' => 'Objectifs intermédiaires',
        'final_goal' => 'Objectifs finaux',
        'achievement' => 'Succès',
    ];

    #[Route('/community', name: 'app_community_wall', methods: ['GET'])]
    public function index(Request $request, CommunityAccessPolicy $access, CommunityFeed $feed): Response
    {
        $viewer = $this->getUser();
        $headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];
        if (!$viewer instanceof User || !$access->canParticipate($viewer)) {
            return $this->render('community/_unavailable.html.twig', ['message' => 'La communauté est indisponible.'], new Response(status: 404, headers: $headers));
        }

        $fragment = $request->query->getBoolean('fragment');
        $updateFilters = $request->query->getBoolean('filter');
        $cookieName = 'community_filters_'.$viewer->getId();
        $requestedTypes = match (true) {
            $updateFilters => $request->query->all('types'),
            $request->query->has('selection') => explode(',', $request->query->getString('selection')),
            $request->cookies->has($cookieName) => explode(',', $request->cookies->getString($cookieName)),
            default => array_keys(self::FILTERS),
        };
        $types = array_values(array_intersect(array_keys(self::FILTERS), array_filter($requestedTypes, 'is_string')));
        try {
            $page = $feed->page($viewer, $updateFilters ? '' : $request->query->getString('before'), types: $types);
        } catch (\InvalidArgumentException) {
            return $this->render('community/_unavailable.html.twig', ['message' => 'Cette page du fil est indisponible.'], new Response(status: 404, headers: $headers));
        }
        $selection = implode(',', $types);
        $nextUrl = $page['nextCursor'] === null ? null : $this->generateUrl('app_community_wall', ['selection' => $selection, 'before' => $page['nextCursor']]);
        $response = $this->render($fragment ? 'community/_profile_publications.html.twig' : 'community/wall.html.twig', [
            'publications' => $page['publications'],
            'nextUrl' => $nextUrl,
            'filters' => self::FILTERS,
            'types' => $types,
            'refreshUrl' => $this->generateUrl('app_community_wall', ['selection' => $selection]),
            'emptyMessage' => match (count($types)) {
                0 => 'Sélectionne au moins un type de publication.',
                count(self::FILTERS) => 'Il n’y a encore aucune publication dans la communauté.',
                default => 'Aucune publication ne correspond aux filtres sélectionnés.',
            },
            'returnTo' => 'wall',
        ], new Response(headers: $headers));
        if ($updateFilters) {
            $response->headers->setCookie(Cookie::create($cookieName, $selection === '' ? '-' : $selection)
                ->withPath($this->generateUrl('app_community_wall'))->withSecure($request->isSecure())
                ->withExpires(new \DateTimeImmutable('+1 year')));
        }

        return $response;
    }
}
