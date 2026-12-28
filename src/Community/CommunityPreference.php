<?php

declare(strict_types=1);

namespace App\Community;

enum CommunityPreference: string
{
    case Enabled = 'enabled';
    case NeverSuggestSharing = 'neverSuggestSharing';
    case AutoShareMilestones = 'autoShareMilestones';
    case AutoShareFinalGoals = 'autoShareFinalGoals';
    case AutoShareAchievements = 'autoShareAchievements';
    case ReactionNotifications = 'reactionNotifications';
    case ShowUnreadCount = 'showUnreadCount';
}
