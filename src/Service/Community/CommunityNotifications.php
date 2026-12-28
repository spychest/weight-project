<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPreference;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

final readonly class CommunityNotifications
{
    public function __construct(private Connection $database, private CommunityAccessPolicy $access)
    {
    }

    /** @return array{items: list<array<string, mixed>>, next: ?int} */
    public function page(User $user, int $before): array
    {
        $cursor = $before === 0 ? [] : $this->database->fetchAssociative(
            'SELECT id, created_at FROM community_notification WHERE id = ? AND recipient_id = ?',
            [$before, $user->getId()],
        );
        if ($cursor === false) {
            return ['items' => [], 'next' => null];
        }
        $rows = $this->database->fetchAllAssociative(
            'SELECT n.id, n.kind, n.created_at, n.read_at, n.publication_id, n.case_id, decision.action
             FROM community_notification n LEFT JOIN community_moderation_decision decision ON decision.id = n.decision_id
             WHERE '.$this->visible().($cursor === [] ? '' : ' AND (n.created_at < :cursorDate OR (n.created_at = :cursorDate AND n.id < :cursorId))')
            .' ORDER BY n.created_at DESC, n.id DESC LIMIT 21',
            $this->parameters($user) + ($cursor === [] ? [] : ['cursorDate' => $cursor['created_at'], 'cursorId' => $cursor['id']]),
            ['communityNow' => Types::DATETIME_IMMUTABLE],
        );
        $items = array_slice($rows, 0, 20);
        foreach ($items as &$item) {
            $item['message'] = self::message($item['kind'], $item['action']);
        }

        return ['items' => $items, 'next' => count($rows) > 20 ? (int) $rows[19]['id'] : null];
    }

    public function unread(User $user): int
    {
        if (!$user->getCommunityPreferences()->isEnabled(CommunityPreference::ShowUnreadCount)) {
            return 0;
        }

        return (int) $this->database->fetchOne(
            'SELECT COUNT(*) FROM community_notification n WHERE n.read_at IS NULL AND '.$this->visible(),
            $this->parameters($user), ['communityNow' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function markRead(User $user, ?int $id): void
    {
        $this->database->executeStatement(
            'UPDATE community_notification n SET n.read_at = :communityNow WHERE n.read_at IS NULL AND '.$this->visible()
            .($id === null ? '' : ' AND n.id = :id'),
            $this->parameters($user) + ($id === null ? [] : ['id' => $id]), ['communityNow' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function deleteOrdinary(User $user, ?int $id): void
    {
        $where = "recipient_id = ? AND kind = 'reaction'".($id === null ? '' : ' AND id = ?');
        $this->database->executeStatement('DELETE FROM community_notification WHERE '.$where, $id === null ? [$user->getId()] : [$user->getId(), $id]);
    }

    /** @return array{viewer: ?int, communityNow: \DateTimeImmutable, reactionsVisible: int, admin: int, cutoff: string} */
    private function parameters(User $user): array
    {
        $now = new \DateTimeImmutable();

        return ['viewer' => $user->getId(), 'communityNow' => $now, 'reactionsVisible' => (int) $this->access->canParticipate($user),
            'admin' => (int) (!$user->isSuspended() && in_array('ROLE_ADMIN', $user->getRoles(), true)),
            'cutoff' => $now->modify('-90 days')->format('Y-m-d H:i:s')];
    }

    private function visible(): string
    {
        return "n.recipient_id = :viewer AND (EXISTS (
                SELECT 1 FROM community_moderation_decision retained
                WHERE retained.id = n.decision_id AND (retained.purge_at IS NULL OR retained.purge_at > :communityNow)
            ) OR (n.kind = 'report_opened' AND :admin = 1 AND EXISTS (
                SELECT 1 FROM community_moderation_case dossier
                WHERE dossier.id = n.case_id AND (dossier.purge_at IS NULL OR dossier.purge_at > :communityNow)
            )) OR (
            n.kind = 'reaction' AND
            :reactionsVisible = 1 AND n.created_at > :cutoff AND EXISTS (
                SELECT 1 FROM community_publication publication
                JOIN community_reaction reaction ON reaction.publication_id = publication.id
                JOIN community_reaction_notice notice ON notice.publication_id = publication.id
                    AND notice.actor_id = reaction.user_id AND notice.reaction_type = reaction.type AND notice.notified = TRUE
                JOIN app_user reactor ON reactor.id = reaction.user_id
                WHERE publication.id = n.publication_id AND publication.author_id = n.recipient_id
                    AND publication.state = 'visible' AND ".$this->access->visibleMemberSql('reactor').'
            )))';
    }

    public static function message(string $kind, ?string $action): string
    {
        return match ($kind) {
            'reaction' => 'Ta publication a reçu de nouvelles réactions.',
            'report_opened' => 'Un nouveau dossier est disponible dans Administration → Communauté.',
            'publication_withdrawn' => 'Une de tes publications a été retirée de la communauté.',
            'sanction_expired' => 'Ta suspension communautaire a expiré.',
            'sanction_lifted' => 'Ta suspension communautaire a été levée.',
            default => match ($action) {
                'reset_avatar' => 'Ton avatar a été réinitialisé.',
                'require_name' => 'Modifie ton pseudonyme dans ton profil pour retrouver l’accès à la communauté.',
                'suspend_temporary' => 'Ton accès à la communauté a été suspendu temporairement.',
                'suspend_permanent' => 'Ton accès à la communauté a été suspendu sans date de fin.',
                default => 'Une décision de modération te concerne.',
            },
        };
    }
}
