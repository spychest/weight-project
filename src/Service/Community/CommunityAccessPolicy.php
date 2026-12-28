<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPreference;
use App\Community\CommunityPublicationState;
use App\Community\CommunityPublicationType;
use App\Entity\CommunityBlock;
use App\Entity\CommunityPublication;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\QueryBuilder;

final class CommunityAccessPolicy
{
    public function __construct(private readonly Connection $database)
    {
    }

    public function canParticipate(User $user): bool
    {
        return $user->getId() !== null && !$user->isSuspended() && !$user->isCommunityAccessRestricted()
            && $user->getCommunityPreferences()->isEnabled(CommunityPreference::Enabled);
    }

    public function canViewProfile(User $viewer, User $member, bool $forUpdate = false): bool
    {
        if (!$this->canParticipate($viewer) || !$this->canParticipate($member)) {
            return false;
        }
        if ($viewer->getId() === $member->getId()) {
            return true;
        }

        return $this->database->fetchOne(
            'SELECT id FROM community_block WHERE (blocker_id = :viewer AND blocked_id = :member)'
            .' OR (blocker_id = :member AND blocked_id = :viewer) LIMIT 1'.($forUpdate ? ' FOR UPDATE' : ''),
            ['viewer' => $viewer->getId(), 'member' => $member->getId()],
        ) === false;
    }

    public function canSuggestSharing(User $user): bool
    {
        return $this->canParticipate($user)
            && !$user->getCommunityPreferences()->isEnabled(CommunityPreference::NeverSuggestSharing);
    }

    public function canShareManually(User $user, CommunityPublicationType $type): bool
    {
        return $this->canParticipate($user)
            && ($type !== CommunityPublicationType::Achievement || $user->getAchievementMode() !== 'hidden');
    }

    public function canSuggestAchievementSharing(User $user): bool
    {
        return $user->getAchievementMode() === 'enabled' && $this->canSuggestSharing($user);
    }

    public function canReceiveReactionNotifications(User $user): bool
    {
        return $this->canParticipate($user)
            && $user->getCommunityPreferences()->isEnabled(CommunityPreference::ReactionNotifications);
    }

    public function canSeeUnreadCount(User $user): bool
    {
        return $this->canParticipate($user)
            && $user->getCommunityPreferences()->isEnabled(CommunityPreference::ShowUnreadCount);
    }

    public function canAutoShare(User $user, CommunityPublicationType $type): bool
    {
        $preference = match ($type) {
            CommunityPublicationType::Recipe => null,
            CommunityPublicationType::Milestone => CommunityPreference::AutoShareMilestones,
            CommunityPublicationType::FinalGoal => CommunityPreference::AutoShareFinalGoals,
            CommunityPublicationType::Achievement => CommunityPreference::AutoShareAchievements,
        };

        return $preference !== null && $this->canParticipate($user)
            && ($type !== CommunityPublicationType::Achievement || $user->getAchievementMode() !== 'hidden')
            && $user->getCommunityPreferences()->isEnabled($preference);
    }

    public function canRead(User $viewer, CommunityPublication $publication, bool $forUpdate = false): bool
    {
        return $publication->getState() === CommunityPublicationState::Visible
            && $this->canViewProfile($viewer, $publication->getAuthor(), $forUpdate);
    }

    public function restrictToVisiblePublications(QueryBuilder $queryBuilder, User $viewer): void
    {
        $queryBuilder->andWhere('publication.state = :visible')->setParameter('visible', CommunityPublicationState::Visible->value);
        $this->restrictToVisibleMembers($queryBuilder, 'author', $viewer);
    }

    public function restrictToVisibleMembers(QueryBuilder $queryBuilder, string $memberAlias, User $viewer): void
    {
        $blockAlias = 'blockFor'.$memberAlias;
        $queryBuilder->andWhere($memberAlias.'.suspendedAt IS NULL')
            ->andWhere($memberAlias.'.communityPreferences.enabled = true')
            ->andWhere($memberAlias.'.communityNameChangeRequired = false AND '.$memberAlias.'.communitySuspensionPermanent = false')
            ->andWhere('('.$memberAlias.'.communitySuspendedUntil IS NULL OR '.$memberAlias.'.communitySuspendedUntil <= :communityNow)')
            ->andWhere('NOT EXISTS (SELECT '.$blockAlias.'.id FROM '.CommunityBlock::class.' '.$blockAlias
                .' WHERE (IDENTITY('.$blockAlias.'.blocker) = :communityViewer AND IDENTITY('.$blockAlias.'.blocked) = '.$memberAlias.'.id)'
                .' OR (IDENTITY('.$blockAlias.'.blocked) = :communityViewer AND IDENTITY('.$blockAlias.'.blocker) = '.$memberAlias.'.id))')
            ->setParameter('communityViewer', $viewer->getId())
            ->setParameter('communityNow', new \DateTimeImmutable());
    }

    /** SQL equivalent of restrictToVisibleMembers for the grouped reaction summary query. */
    public function visibleMemberSql(string $memberAlias): string
    {
        return $memberAlias.'.community_enabled = TRUE AND '.$memberAlias.'.suspended_at IS NULL'
            .' AND '.$memberAlias.'.community_name_change_required = FALSE AND '.$memberAlias.'.community_suspension_permanent = FALSE'
            .' AND ('.$memberAlias.'.community_suspended_until IS NULL OR '.$memberAlias.'.community_suspended_until <= :communityNow)'
            .' AND NOT EXISTS (SELECT 1 FROM community_block member_block'
            .' WHERE (member_block.blocker_id = :viewer AND member_block.blocked_id = '.$memberAlias.'.id)'
            .' OR (member_block.blocked_id = :viewer AND member_block.blocker_id = '.$memberAlias.'.id))';
    }

    public function canReact(User $user, CommunityPublication $publication, bool $forUpdate = false): bool
    {
        return !$this->isAuthor($user, $publication) && $this->canRead($user, $publication, $forUpdate);
    }

    public function canWithdraw(User $user, CommunityPublication $publication): bool
    {
        return $this->canParticipate($user) && $this->isAuthor($user, $publication);
    }

    private function isAuthor(User $user, CommunityPublication $publication): bool
    {
        return $user->getId() !== null && $user->getId() === $publication->getAuthor()->getId();
    }
}
