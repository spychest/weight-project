<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Community\CommunityModeration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'project:community:moderation:clean', description: 'Clôture les suspensions expirées et purge les données de modération arrivées à échéance.')]
final class CleanCommunityModerationCommand extends Command
{
    public function __construct(private readonly CommunityModeration $moderation)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->moderation->clean(new \DateTimeImmutable());
        $output->writeln(sprintf('%d enregistrement(s) supprimé(s).', $count));

        return Command::SUCCESS;
    }
}
