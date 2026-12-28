<?php

declare(strict_types=1);

namespace App\Community;

enum CommunityPublicationState: string
{
    case Visible = 'visible';
    case Hidden = 'hidden';
    case Invalidated = 'invalidated';
    case Withdrawn = 'withdrawn';
    case Moderated = 'moderated';

    public function preservesUniqueness(): bool
    {
        return $this === self::Withdrawn || $this === self::Moderated;
    }
}
