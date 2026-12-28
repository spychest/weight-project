<?php

declare(strict_types=1);

namespace App\Community;

enum CommunityPublicationType: string
{
    case Recipe = 'recipe';
    case Milestone = 'milestone';
    case FinalGoal = 'final_goal';
    case Achievement = 'achievement';

    public function validateSourceKey(string $sourceKey): void
    {
        $pattern = match ($this) {
            self::Recipe => '/\A[1-9][0-9]{0,18}\z/',
            self::Milestone => '/\A(?:[1-9][0-9]{0,18}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\z/',
            self::FinalGoal => '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/',
            self::Achievement => '/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/',
        };

        if (strlen($sourceKey) > 40 || preg_match($pattern, $sourceKey) !== 1) {
            throw new \InvalidArgumentException('Identifiant de source communautaire invalide.');
        }
    }
}
