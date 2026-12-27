<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ReleaseHistory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ReleaseHistoryController extends AbstractController
{
    #[Route('/versions', name: 'app_release_history', methods: ['GET'])]
    public function index(ReleaseHistory $history): Response
    {
        return $this->render('release_history/index.html.twig', [
            'releases' => $history->entries(),
            'currentVersion' => $history->currentVersion(),
            'categories' => ReleaseHistory::CATEGORIES,
        ]);
    }
}
