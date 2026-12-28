<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPublicationOrigin;
use App\Community\CommunityPublicationState;
use App\Community\CommunityPublicationType;
use App\Community\CommunityReactionType;
use App\Entity\CommunityPublication;
use App\Entity\CommunityReaction;
use App\Entity\User;
use App\Repository\CommunityPublicationRepository;
use App\Repository\CommunityReactionRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** @phpstan-import-type PublicationCard from CommunityPublicationProjection */
final class CommunityPublicationService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CommunityPublicationRepository $publications,
        private readonly CommunityReactionRepository $reactions,
        private readonly CommunityAccessPolicy $accessPolicy,
        private readonly CommunityPublicationProjection $projection,
        private readonly CommunityNotificationWriter $notifications,
    ) {
    }

    /** @return array{state: 'share'|'view'|'already_shared'|'unavailable', preview: ?PublicationCard, publicationId: ?int} */
    public function preview(User $author, CommunityPublicationType $type, string $sourceKey): array
    {
        $type->validateSourceKey($sourceKey);
        $state = ['state' => 'unavailable', 'preview' => null, 'publicationId' => null];
        if (!$this->accessPolicy->canShareManually($author, $type)) {
            return $state;
        }

        $publication = $this->publications->findOneBy(['author' => $author, 'type' => $type, 'sourceKey' => $sourceKey]);
        if ($publication?->getState()->preservesUniqueness()) {
            $state['state'] = 'already_shared';

            return $state;
        }
        $preview = $this->projection->forSource($author, $type, $sourceKey, newShare: $publication?->getState() !== CommunityPublicationState::Visible);
        if ($preview === null || $publication?->getState() === CommunityPublicationState::Hidden) {
            return $state;
        }

        return $publication?->getState() === CommunityPublicationState::Visible
            ? ['state' => 'view', 'preview' => $preview, 'publicationId' => $publication->getId()]
            : ['state' => 'share', 'preview' => $preview, 'publicationId' => null];
    }

    public function confirmManual(User $author, CommunityPublicationType $type, string $sourceKey, bool $confirmed): ?CommunityPublication
    {
        if (!$confirmed) {
            throw new \InvalidArgumentException('Confirme explicitement le partage.');
        }

        return $this->publish($author, $type, $sourceKey, automatic: false);
    }

    public function publishAutomatically(
        User $author,
        CommunityPublicationType $type,
        string $sourceKey,
        CommunityPublicationOrigin $origin,
    ): ?CommunityPublication {
        if ($origin !== CommunityPublicationOrigin::LiveEvent || $type === CommunityPublicationType::Recipe) {
            return null;
        }
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Le partage automatique doit rejoindre la transaction de l’événement métier.');
        }

        return $this->publish($author, $type, $sourceKey, automatic: true);
    }

    private function publish(User $author, CommunityPublicationType $type, string $sourceKey, bool $automatic): ?CommunityPublication
    {
        $type->validateSourceKey($sourceKey);

        return $this->entityManager->getConnection()->transactional(function () use ($author, $type, $sourceKey, $automatic): ?CommunityPublication {
            $this->lockParticipants($author);
            if ($automatic && !$this->accessPolicy->canAutoShare($author, $type)) {
                return null;
            }
            if (!$automatic && !$this->accessPolicy->canShareManually($author, $type)) {
                throw new AccessDeniedException();
            }

            $publication = $this->publications->findBySourceForUpdate($author, $type, $sourceKey);
            if ($publication !== null) {
                $this->entityManager->refresh($publication, LockMode::PESSIMISTIC_WRITE);
                if ($publication->getState()->preservesUniqueness() || $publication->getState() === CommunityPublicationState::Hidden) {
                    return null;
                }
            }
            if ($this->projection->forSource($author, $type, $sourceKey, forUpdate: true, newShare: $publication?->getState() !== CommunityPublicationState::Visible) === null) {
                if ($automatic) {
                    return null;
                }
                throw new AccessDeniedException();
            }
            if ($publication?->getState() === CommunityPublicationState::Visible) {
                return $publication;
            }
            if ($publication !== null) {
                $this->reactions->removeForPublication($publication);
                $this->entityManager->remove($publication);
                $this->entityManager->flush();
            }
            $publication = new CommunityPublication($author, $type, $sourceKey);
            $this->entityManager->persist($publication);
            $this->entityManager->flush();

            return $publication;
        });
    }

    public function withdraw(User $actor, CommunityPublication $publication, bool $confirmed): void
    {
        if (!$confirmed) {
            throw new \InvalidArgumentException('Confirme explicitement le retrait.');
        }
        $this->entityManager->getConnection()->transactional(function () use ($actor, $publication): void {
            $this->lockParticipants($actor, $publication->getAuthor());
            $this->entityManager->refresh($publication, LockMode::PESSIMISTIC_WRITE);
            if ($publication->getState()->preservesUniqueness() || !$this->accessPolicy->canWithdraw($actor, $publication)) {
                throw new AccessDeniedException();
            }

            $publication->withdraw();
            $this->reactions->removeForPublication($publication);
            $this->entityManager->flush();
        });
    }

    public function setTemporarilyHidden(CommunityPublication $publication, bool $hidden): void
    {
        $this->entityManager->getConnection()->transactional(function () use ($publication, $hidden): void {
            $this->lockParticipants($publication->getAuthor());
            $this->entityManager->refresh($publication, LockMode::PESSIMISTIC_WRITE);
            if ($hidden) {
                $publication->hide();
            } elseif ($publication->getState() === CommunityPublicationState::Hidden
                && $this->projection->forSource($publication->getAuthor(), $publication->getType(), $publication->getSourceKey(), forUpdate: true) !== null) {
                $publication->reveal();
            }
            $this->entityManager->flush();
        });
    }

    /** For trusted business callers, including future per-type source deletion handlers. */
    public function invalidate(CommunityPublication $publication): void
    {
        $this->entityManager->getConnection()->transactional(function () use ($publication): void {
            $author = $publication->getAuthor();
            $this->lockParticipants($author);
            $currentPublication = $this->publications->findBySourceForUpdate($author, $publication->getType(), $publication->getSourceKey());
            if ($currentPublication === null || $currentPublication->getId() !== $publication->getId()) {
                return;
            }
            $this->entityManager->refresh($currentPublication, LockMode::PESSIMISTIC_WRITE);
            if ($currentPublication->getState()->preservesUniqueness()) {
                return;
            }
            $this->reactions->removeForPublication($currentPublication);
            $this->entityManager->remove($currentPublication);
            $this->entityManager->flush();
        });
    }

    public function withdrawForModeration(CommunityPublication $publication): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Le retrait doit rejoindre la transaction de modération.');
        }
        $current = $this->publications->findBySourceForUpdate($publication->getAuthor(), $publication->getType(), $publication->getSourceKey());
        if ($current === null || $current->getId() !== $publication->getId()) {
            throw new \DomainException('Cette publication a déjà été retirée ou n’existe plus.');
        }
        $this->entityManager->refresh($current, LockMode::PESSIMISTIC_WRITE);
        if ($current->getState()->preservesUniqueness()) {
            throw new \DomainException('Cette publication a déjà été retirée ou n’existe plus.');
        }

        $current->withdrawAdministratively();
        $this->reactions->removeForPublication($current);
        $this->entityManager->flush();
    }

    /** Clean up publication data before a recipe is deleted in the same transaction. */
    public function removeForDeletedRecipe(User $author, int $recipeId): void
    {
        $this->lockParticipants($author);
        $publication = $this->publications->findBySourceForUpdate($author, CommunityPublicationType::Recipe, (string) $recipeId);
        if ($publication !== null) {
            $this->reactions->removeForPublication($publication);
            $this->entityManager->remove($publication);
        }
    }

    public function invalidateSource(User $author, CommunityPublicationType $type, string $sourceKey): void
    {
        $this->lockParticipants($author);
        $publication = $this->publications->findBySourceForUpdate($author, $type, $sourceKey);
        if ($publication !== null) {
            $this->invalidate($publication);
        }
    }

    public function setReaction(User $actor, CommunityPublication $publication, CommunityReactionType $type, bool $enabled): void
    {
        $this->entityManager->getConnection()->transactional(function () use ($actor, $publication, $type, $enabled): void {
            $this->lockParticipants($actor, $publication->getAuthor());
            $currentPublication = $this->publications->findBySourceForUpdate($publication->getAuthor(), $publication->getType(), $publication->getSourceKey());
            if ($currentPublication?->getId() !== $publication->getId()) {
                throw new AccessDeniedException();
            }
            $this->entityManager->refresh($publication, LockMode::PESSIMISTIC_WRITE);
            if (!$this->accessPolicy->canReact($actor, $publication, forUpdate: true)
                || $this->projection->forSource($publication->getAuthor(), $publication->getType(), $publication->getSourceKey(), forUpdate: true) === null) {
                throw new AccessDeniedException();
            }

            $reaction = $this->reactions->findByTypeForUpdate($publication, $actor, $type);
            if ($enabled && $reaction === null) {
                $this->entityManager->persist(new CommunityReaction($publication, $actor, $type));
                $this->notifications->reaction($actor, $publication, $type);
            } elseif (!$enabled && $reaction !== null) {
                $this->entityManager->remove($reaction);
            }
            $this->entityManager->flush();
        });
    }

    private function lockParticipants(User ...$participants): void
    {
        $participantsById = [];
        foreach ($participants as $participant) {
            $id = $participant->getId() ?? throw new AccessDeniedException();
            $participantsById[$id] = $participant;
        }
        ksort($participantsById, SORT_NUMERIC);
        foreach ($participantsById as $participant) {
            $this->entityManager->refresh($participant, LockMode::PESSIMISTIC_WRITE);
        }
    }
}
