<?php

declare(strict_types=1);

namespace App\Community;

final readonly class CommunityModerationEvent
{
    public function __construct(
        public string $type,
        public int $memberId,
        public ?int $caseId,
        public ?int $decisionId = null,
    ) {
    }
}
