<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityNotifications;
use Twig\Attribute\AsTwigFunction;

final readonly class CommunityExtension
{
    public function __construct(private CommunityAccessPolicy $access, private CommunityNotifications $notifications)
    {
    }

    #[AsTwigFunction('can_access_community')]
    public function canAccess(?User $viewer): bool
    {
        return $viewer !== null && $this->access->canParticipate($viewer);
    }

    #[AsTwigFunction('community_unread_notifications')]
    public function unread(User $viewer): int
    {
        return $this->notifications->unread($viewer);
    }
}
