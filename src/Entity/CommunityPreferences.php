<?php

declare(strict_types=1);

namespace App\Entity;

use App\Community\CommunityPreference;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
final class CommunityPreferences
{
    #[ORM\Column(options: ['default' => true])]
    private bool $enabled = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $neverSuggestSharing = true;

    #[ORM\Column(options: ['default' => false])]
    private bool $autoShareMilestones = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $autoShareFinalGoals = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $autoShareAchievements = false;

    #[ORM\Column(options: ['default' => true])]
    private bool $reactionNotifications = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $showUnreadCount = true;

    public function isEnabled(CommunityPreference $preference): bool
    {
        return match ($preference) {
            CommunityPreference::Enabled => $this->enabled,
            CommunityPreference::NeverSuggestSharing => $this->neverSuggestSharing,
            CommunityPreference::AutoShareMilestones => $this->autoShareMilestones,
            CommunityPreference::AutoShareFinalGoals => $this->autoShareFinalGoals,
            CommunityPreference::AutoShareAchievements => $this->autoShareAchievements,
            CommunityPreference::ReactionNotifications => $this->reactionNotifications,
            CommunityPreference::ShowUnreadCount => $this->showUnreadCount,
        };
    }

    public function set(CommunityPreference $preference, bool $enabled): void
    {
        match ($preference) {
            CommunityPreference::Enabled => $this->enabled = $enabled,
            CommunityPreference::NeverSuggestSharing => $this->neverSuggestSharing = $enabled,
            CommunityPreference::AutoShareMilestones => $this->autoShareMilestones = $enabled,
            CommunityPreference::AutoShareFinalGoals => $this->autoShareFinalGoals = $enabled,
            CommunityPreference::AutoShareAchievements => $this->autoShareAchievements = $enabled,
            CommunityPreference::ReactionNotifications => $this->reactionNotifications = $enabled,
            CommunityPreference::ShowUnreadCount => $this->showUnreadCount = $enabled,
        };
    }
}
