<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPublicationType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @phpstan-type RecipeCard array{id: int, title: string, photoFilename: ?string, servings: int, setupTimeMinutes: ?int, preparationTimeMinutes: ?int, vegetarian: bool, vegan: bool, glutenFree: bool}
 */
final readonly class CommunityRecipeSource implements CommunityPublicationSource
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function type(): CommunityPublicationType
    {
        return CommunityPublicationType::Recipe;
    }

    public function findEligibleOwners(array $sourceKeys, bool $forUpdate): array
    {
        return array_map(static fn (array $source): array => [$source['owner']], $this->findCards($sourceKeys, $forUpdate));
    }

    /**
     * @param list<string> $sourceKeys
     * @return array<int, array{owner: int, card: RecipeCard}>
     */
    public function findCards(array $sourceKeys, bool $forUpdate = false): array
    {
        $ids = [];
        foreach ($sourceKeys as $sourceKey) {
            $id = (int) $sourceKey;
            if ($id > 0 && $id <= 2147483647 && (string) $id === $sourceKey) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $query = $this->entityManager->createQuery(
            'SELECT recipe.id, recipe.title, recipe.photoFilename, recipe.servings, recipe.setupTimeMinutes,
                recipe.preparationTimeMinutes, recipe.vegetarian, recipe.vegan, recipe.glutenFree, IDENTITY(profile.user) AS owner
            FROM App\Entity\Recipe recipe JOIN recipe.profile profile
            WHERE recipe.id IN (:ids) AND profile.user IS NOT NULL',
        )->setParameter('ids', $ids, ArrayParameterType::INTEGER);
        if ($forUpdate) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        $results = [];
        foreach ($query->getArrayResult() as $row) {
            $owner = (int) $row['owner'];
            unset($row['owner']);
            $results[$row['id']] = ['owner' => $owner, 'card' => $row];
        }

        return $results;
    }
}
