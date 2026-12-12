<?php

declare(strict_types=1);

namespace App\Service\Achievement;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type Definition array{id: string, title: string, description: string, lockedDescription: string, category: string, condition: string, threshold: int, unit?: string, hidden?: bool, illustration: string, order: int}
 */
final class AchievementCatalog
{
    /** @var array<string, Definition>|null */
    private ?array $definitions = null;

    public function __construct(#[Autowire('%kernel.project_dir%')] private readonly string $projectDirectory)
    {
    }

    /** @return array<string, Definition> */
    public function all(): array
    {
        if ($this->definitions === null) {
            $catalog = file_get_contents($this->projectDirectory.'/resources/achievements/catalog.json');
            if ($catalog === false) {
                throw new \RuntimeException('Catalogue des succès introuvable.');
            }

            /** @var list<Definition> $definitions */
            $definitions = json_decode($catalog, true, flags: JSON_THROW_ON_ERROR);
            usort($definitions, static fn (array $first, array $second): int => $first['order'] <=> $second['order']);
            $this->definitions = array_column($definitions, null, 'id');
        }

        return $this->definitions;
    }

    /** @return list<Definition> */
    public function forCondition(string $condition): array
    {
        return array_values(array_filter($this->all(), static fn (array $definition): bool => $definition['condition'] === $condition));
    }
}
