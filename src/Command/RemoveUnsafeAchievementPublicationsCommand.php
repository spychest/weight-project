<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Community\CommunityAchievementSource;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'project:achievements:remove-unsafe-publications', description: 'Contrôle les publications de succès dont la définition ne respecte plus la politique de confidentialité.')]
final readonly class RemoveUnsafeAchievementPublicationsCommand
{
    public function __construct(private Connection $connection, private CommunityAchievementSource $source)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Supprime les publications dont la définition n’est plus validée.')] bool $apply = false): int
    {
        $count = $this->connection->transactional(function () use ($apply): int {
            $unsafeKeys = array_values(array_filter(
                $this->connection->fetchFirstColumn("SELECT DISTINCT source_key FROM community_publication WHERE type = 'achievement' AND state NOT IN ('withdrawn', 'moderated')"),
                fn (string $key): bool => $this->source->card($key) === null,
            ));
            if ($unsafeKeys === []) {
                return 0;
            }
            $where = " WHERE type = 'achievement' AND state NOT IN ('withdrawn', 'moderated') AND source_key IN (?)";

            return $apply
                ? (int) $this->connection->executeStatement('DELETE FROM community_publication'.$where, [$unsafeKeys], [ArrayParameterType::STRING])
                : (int) $this->connection->fetchOne('SELECT COUNT(*) FROM community_publication'.$where, [$unsafeKeys], [ArrayParameterType::STRING]);
        });
        $io->success(sprintf('%d publication(s) %s.', $count, $apply ? 'supprimée(s)' : 'à supprimer'));

        return Command::SUCCESS;
    }
}
