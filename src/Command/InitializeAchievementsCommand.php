<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Service\Achievement\AchievementBackfill;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'project:achievements:initialize', description: 'Attribue les succès dont les actions historiques sont vérifiables.')]
final class InitializeAchievementsCommand
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AchievementBackfill $backfill,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $lastUserId = 0;
        $processed = 0;
        do {
            /** @var list<User> $users */
            $users = $this->entityManager->createQuery(
                'SELECT account FROM App\Entity\User account WHERE account.id > :lastId ORDER BY account.id',
            )->setParameter('lastId', $lastUserId)->setMaxResults(100)->getResult();
            foreach ($users as $user) {
                $this->backfill->initialize($user);
                $lastUserId = (int) $user->getId();
                ++$processed;
            }
            $this->entityManager->clear();
        } while ($users !== []);

        $io->success(sprintf('%d compte(s) parcouru(s).', $processed));

        return Command::SUCCESS;
    }
}
