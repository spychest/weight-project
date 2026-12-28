<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Entity\CommunityPublication;
use App\Entity\User;
use App\Repository\CommunityPublicationRepository;

/**
 * @phpstan-import-type PublicationCard from CommunityPublicationProjection
 * @phpstan-import-type RecipeCard from CommunityRecipeSource
 * @phpstan-import-type ReactionSummary from CommunityReactionView
 * @phpstan-type FeedCard array{label: string, recipe?: RecipeCard, illustration?: string, description?: string, id: int, type: string, date: ?\DateTimeImmutable, authorId: int, authorName: string, hasAvatar: bool, canWithdraw: bool, reactions?: ReactionSummary}
 */
final readonly class CommunityFeed
{
    public function __construct(
        private CommunityPublicationRepository $publications,
        private CommunityPublicationProjection $projection,
        private CommunityAccessPolicy $access,
        private CommunityAvatarProvider $avatars,
        private CommunityReactionView $reactions,
    ) {
    }

    /**
     * @param list<string>|null $types
     * @return array{publications: list<FeedCard>, nextCursor: ?string}
     */
    public function page(User $viewer, string $cursor = '', ?User $member = null, ?array $types = null): array
    {
        $beforeId = null;
        $beforeDate = null;
        if ($cursor !== '') {
            if (preg_match('/\A([1-9][0-9]{0,9})\.([0-9]{14})\z/', $cursor, $parts) !== 1) {
                throw new \InvalidArgumentException('Curseur communautaire invalide.');
            }
            $beforeId = (int) $parts[1];
            $beforeDate = \DateTimeImmutable::createFromFormat('!YmdHis', $parts[2]);
            if ($beforeDate === false || $beforeDate->format('YmdHis') !== $parts[2]) {
                throw new \InvalidArgumentException('Curseur communautaire invalide.');
            }
        }

        $items = [];
        $lastCursor = null;
        do {
            $batch = $this->publications->findVisibleBatch($viewer, $beforeId, $member, $beforeDate, $types);
            $cards = $this->projection->forPublications($batch['publications']);
            foreach ($batch['publications'] as $publication) {
                $id = $publication->getId();
                $date = $publication->getPublishedAt();
                if ($id === null || $date === null || !isset($cards[$id])) {
                    continue;
                }
                if (count($items) === CommunityPublicationRepository::BATCH_SIZE) {
                    return ['publications' => $this->withReactions($viewer, $items), 'nextCursor' => $lastCursor];
                }
                $items[] = $this->card($viewer, $publication, $cards[$id]);
                $lastCursor = $id.'.'.$date->format('YmdHis');
            }
            $beforeId = $batch['nextCursor'];
            $beforeDate = $beforeId === null ? null : $batch['publications'][count($batch['publications']) - 1]->getPublishedAt();
        } while ($beforeId !== null && $beforeDate !== null);

        return ['publications' => $this->withReactions($viewer, $items), 'nextCursor' => null];
    }

    /** @param list<FeedCard> $items
     *  @return list<FeedCard>
     */
    public function withReactions(User $viewer, array $items): array
    {
        $summaries = $this->reactions->summaries($viewer, array_column($items, 'id'));
        foreach ($items as &$item) {
            $item['reactions'] = $summaries[$item['id']];
        }

        return $items;
    }

    /** @param PublicationCard $content
     *  @return FeedCard
     */
    public function card(User $viewer, CommunityPublication $publication, array $content): array
    {
        $author = $publication->getAuthor();
        $profile = $author->getProfile();

        return $content + [
            'id' => $publication->getId() ?? throw new \LogicException('Publication non enregistrée.'),
            'date' => $publication->getPublishedAt(),
            'type' => $publication->getType()->value,
            'authorId' => $author->getId() ?? throw new \LogicException('Auteur non enregistré.'),
            'authorName' => trim($profile?->getDisplayName() ?? '') ?: 'Membre',
            'hasAvatar' => $profile !== null && $this->avatars->hasAvatar($profile),
            'canWithdraw' => $this->access->canWithdraw($viewer, $publication),
        ];
    }
}
