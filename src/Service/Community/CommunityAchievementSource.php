<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPublicationType;
use App\Service\Achievement\AchievementCatalog;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class CommunityAchievementSource implements CommunityPublicationSource
{
    private const COMMUNITY_DESCRIPTIONS = [
        'google' => 'Vous avez configuré une option de connexion.',
    ];

    /** @var array<string, string>|null */
    private ?array $reviewedDefinitions = null;

    /** @var array<string, array{label: string, illustration: string, description?: string}|null> */
    private array $cards = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly AchievementCatalog $catalog,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDirectory,
    ) {
    }

    public function type(): CommunityPublicationType
    {
        return CommunityPublicationType::Achievement;
    }

    public function isInCatalog(string $id): bool
    {
        return isset($this->catalog->all()[$id]);
    }

    public function findEligibleOwners(array $sourceKeys, bool $forUpdate): array
    {
        return $this->findOwners($sourceKeys, $forUpdate);
    }

    /**
     * @param list<string> $sourceKeys
     * @param list<int> $userIds
     * @return array<string|int, list<int>>
     */
    public function findOwners(array $sourceKeys, bool $forUpdate, array $userIds = []): array
    {
        $sourceKeys = array_values(array_filter($sourceKeys, fn (string $key): bool => $this->card($key) !== null));
        if ($sourceKeys === []) {
            return [];
        }
        $sql = 'SELECT achievement_id, user_id FROM achievement_unlock WHERE achievement_id IN (?)';
        $parameters = [$sourceKeys];
        $types = [ArrayParameterType::STRING];
        if ($userIds !== []) {
            $sql .= ' AND user_id IN (?)';
            $parameters[] = $userIds;
            $types[] = ArrayParameterType::INTEGER;
        }
        $rows = $this->connection->fetchAllAssociative($sql.($forUpdate ? ' FOR UPDATE' : ''), $parameters, $types);
        $owners = [];
        foreach ($rows as $row) {
            $owners[$row['achievement_id']][] = (int) $row['user_id'];
        }

        return $owners;
    }

    /** @return array{label: string, illustration: string, description?: string}|null */
    public function card(string $id): ?array
    {
        if (array_key_exists($id, $this->cards)) {
            return $this->cards[$id];
        }
        $definition = $this->catalog->all()[$id] ?? null;
        if ($definition === null) {
            return $this->cards[$id] = ['label' => 'Succès débloqué', 'illustration' => 'images/achievements/hidden.svg'];
        }
        $illustration = $definition['illustration'];
        if (preg_match('~\Aimages/achievements/[a-z0-9-]+\.svg\z~', $illustration) !== 1) {
            return $this->cards[$id] = null;
        }
        $file = $this->projectDirectory.'/public/'.$illustration;
        $contents = is_file($file) ? file_get_contents($file) : false;
        if ($contents === false) {
            return $this->cards[$id] = null;
        }
        $reviewed = $this->reviewedDefinitions();
        $fingerprint = hash('sha256', $definition['title']."\n".$definition['description']."\n".$illustration."\n".str_replace("\r\n", "\n", $contents));

        return $this->cards[$id] = ($reviewed[$id] ?? null) === $fingerprint
            ? [
                'label' => $definition['title'],
                'illustration' => $illustration,
                'description' => self::COMMUNITY_DESCRIPTIONS[$id] ?? $definition['description'],
            ]
            : null;
    }

    /** @return array<string, string> */
    private function reviewedDefinitions(): array
    {
        if ($this->reviewedDefinitions === null) {
            $file = file_get_contents($this->projectDirectory.'/resources/achievements/community-reviewed.json');
            if ($file === false) {
                throw new \RuntimeException('Les définitions communautaires vérifiées sont introuvables.');
            }
            /** @var array<string, string> $reviewed */
            $reviewed = json_decode($file, true, flags: JSON_THROW_ON_ERROR);
            $this->reviewedDefinitions = $reviewed;
        }

        return $this->reviewedDefinitions;
    }
}
