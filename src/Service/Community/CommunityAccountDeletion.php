<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

final readonly class CommunityAccountDeletion
{
    public function __construct(
        private EntityManagerInterface $manager,
        private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')] private string $projectDirectory,
    ) {
    }

    public function delete(User $user): void
    {
        $avatar = $user->getProfile()?->getAvatarFilename();
        $this->manager->wrapInTransaction(function () use ($user): void {
            $database = $this->manager->getConnection();
            $id = $user->getId();
            $database->fetchOne('SELECT id FROM app_user WHERE id = ? FOR UPDATE', [$id]);
            $publications = $database->fetchFirstColumn('SELECT DISTINCT publication_id FROM community_reaction_notice WHERE actor_id = ?', [$id]);
            $cases = $database->fetchFirstColumn('SELECT case_id FROM community_report WHERE reporter_id = ?', [$id]);
            $this->manager->remove($user);
            $this->manager->flush();
            foreach ($publications as $publicationId) {
                $database->executeStatement(
                    'DELETE FROM community_notification WHERE publication_id = ?
                     AND NOT EXISTS (SELECT 1 FROM community_reaction_notice WHERE publication_id = ? AND notified = TRUE)',
                    [$publicationId, $publicationId],
                );
            }
            foreach ($cases as $caseId) {
                $database->executeStatement(
                    'DELETE FROM community_moderation_case WHERE id = ? AND resolved_at IS NULL
                     AND NOT EXISTS (SELECT 1 FROM community_report WHERE case_id = ?)',
                    [$caseId, $caseId],
                );
            }
        });

        if ($avatar !== null && preg_match('/\A[a-z0-9][a-z0-9_-]*\.(?:jpg|jpeg|png|webp)\z/i', $avatar) === 1) {
            try {
                (new Filesystem())->remove($this->projectDirectory.'/public/uploads/profiles/'.$avatar);
            } catch (IOExceptionInterface) {
                $this->logger->warning('Le fichier d’avatar d’un compte supprimé n’a pas pu être effacé.');
            }
        }
    }
}
