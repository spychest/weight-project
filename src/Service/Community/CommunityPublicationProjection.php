<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPublicationType;
use App\Entity\CommunityPublication;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * @phpstan-import-type RecipeCard from CommunityRecipeSource
 * @phpstan-type PublicationCard array{label: string, recipe?: RecipeCard, illustration?: string, description?: string}
 */
final class CommunityPublicationProjection
{
    /** @var array<string, CommunityPublicationSource> */
    private array $sources = [];

    /** @param iterable<CommunityPublicationSource> $sources */
    public function __construct(#[AutowireIterator(CommunityPublicationSource::class)] iterable $sources)
    {
        foreach ($sources as $source) {
            $type = $source->type()->value;
            if (isset($this->sources[$type])) {
                throw new \LogicException('Plusieurs intégrations existent pour le type '.$type);
            }
            $this->sources[$type] = $source;
        }
    }

    /** @return PublicationCard|null */
    public function forSource(User $author, CommunityPublicationType $type, string $sourceKey, bool $forUpdate = false, bool $newShare = false): ?array
    {
        $source = $this->sources[$type->value] ?? null;
        if ($newShare && $source instanceof CommunityAchievementSource && !$source->isInCatalog($sourceKey)) {
            return null;
        }
        if ($source instanceof CommunityRecipeSource) {
            $recipe = $source->findCards([$sourceKey], $forUpdate)[$sourceKey] ?? null;

            return $recipe !== null && $recipe['owner'] === $author->getId()
                ? $this->project($type) + ['recipe' => $recipe['card']]
                : null;
        }
        $owners = $source instanceof CommunityAchievementSource && $author->getId() !== null
            ? $source->findOwners([$sourceKey], $forUpdate, [$author->getId()])
            : ($source?->findEligibleOwners([$sourceKey], $forUpdate) ?? []);

        if (!in_array($author->getId(), $owners[$sourceKey] ?? [], true)) {
            return null;
        }

        return $source instanceof CommunityAchievementSource ? $source->card($sourceKey) : $this->project($type);
    }

    /**
     * @param list<CommunityPublication> $publications
     * @return array<int, PublicationCard>
     */
    public function forPublications(array $publications): array
    {
        $keysByType = [];
        $achievementOwners = [];
        foreach ($publications as $publication) {
            $keysByType[$publication->getType()->value][] = $publication->getSourceKey();
            if ($publication->getType() === CommunityPublicationType::Achievement && $publication->getAuthor()->getId() !== null) {
                $achievementOwners[] = $publication->getAuthor()->getId();
            }
        }
        $ownersByType = [];
        $recipes = [];
        foreach ($keysByType as $type => $keys) {
            $source = $this->sources[$type] ?? null;
            $uniqueKeys = array_values(array_unique($keys));
            if ($source instanceof CommunityRecipeSource) {
                $recipes = $source->findCards($uniqueKeys);
                $ownersByType[$type] = array_map(static fn (array $recipe): array => [$recipe['owner']], $recipes);
            } elseif ($source instanceof CommunityAchievementSource) {
                $ownersByType[$type] = $source->findOwners($uniqueKeys, false, array_values(array_unique($achievementOwners)));
            } else {
                $ownersByType[$type] = $source?->findEligibleOwners($uniqueKeys, false) ?? [];
            }
        }
        $projections = [];
        foreach ($publications as $publication) {
            $type = $publication->getType();
            $owners = $ownersByType[$type->value][$publication->getSourceKey()] ?? [];
            $id = $publication->getId();
            if ($id !== null && in_array($publication->getAuthor()->getId(), $owners, true)) {
                $source = $this->sources[$type->value] ?? null;
                $card = $source instanceof CommunityAchievementSource ? $source->card($publication->getSourceKey()) : $this->project($type);
                if ($card === null) {
                    continue;
                }
                $projections[$id] = $card;
                if ($type === CommunityPublicationType::Recipe && isset($recipes[$publication->getSourceKey()])) {
                    $projections[$id]['recipe'] = $recipes[$publication->getSourceKey()]['card'];
                }
            }
        }

        return $projections;
    }

    /** @return array{label: string} */
    private function project(CommunityPublicationType $type): array
    {
        return ['label' => match ($type) {
            CommunityPublicationType::Recipe => 'Partage d’une recette',
            CommunityPublicationType::Milestone, CommunityPublicationType::FinalGoal, CommunityPublicationType::Achievement => 'Partage d’un accomplissement',
        }];
    }
}
