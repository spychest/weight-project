<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Profile;
use App\Entity\User;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityAvatarProvider;
use App\Service\Community\CommunityNotifications;
use Twig\Attribute\AsTwigFunction;

final readonly class CommunityExtension
{
    public function __construct(private CommunityAccessPolicy $access, private CommunityNotifications $notifications, private CommunityAvatarProvider $avatars)
    {
    }

    #[AsTwigFunction('has_community_avatar')]
    public function hasAvatar(?Profile $profile): bool
    {
        return $profile !== null && $this->avatars->hasAvatar($profile);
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
