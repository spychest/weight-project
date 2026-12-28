<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

use App\Community\CommunityPublicationType;
use App\Service\Community\CommunityPublicationSource;

final class CommunityTestSource implements CommunityPublicationSource
{
    /** @var array<string|int, list<int>> */
    public array $owners = [];

    public bool $lastReadForUpdate = false;

    public function __construct(private readonly CommunityPublicationType $publicationType)
    {
    }

    public function type(): CommunityPublicationType
    {
        return $this->publicationType;
    }

    public function findEligibleOwners(array $sourceKeys, bool $forUpdate): array
    {
        $this->lastReadForUpdate = $forUpdate;

        return array_intersect_key($this->owners, array_flip($sourceKeys));
    }
}
