<?php

declare(strict_types=1);

namespace App\Community;

enum CommunityReactionType: string
{
    case Encourage = 'encourage';
    case Congratulate = 'congratulate';
    case Thank = 'thank';

    public function label(): string
    {
        return match ($this) {
            self::Encourage => 'Encourager',
            self::Congratulate => 'Féliciter',
            self::Thank => 'Remercier',
        };
    }
}
