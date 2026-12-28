<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPublicationType;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag]
interface CommunityPublicationSource
{
    public function type(): CommunityPublicationType;

    /**
     * Return only existing, genuinely eligible sources and their owner IDs.
     * During confirmation, lock the relevant source data through the publication transaction.
     *
     * @param list<string> $sourceKeys
     * @return array<string|int, list<int>>
     */
    public function findEligibleOwners(array $sourceKeys, bool $forUpdate): array;
}
