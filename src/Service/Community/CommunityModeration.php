<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityModerationAction as Action;
use App\Community\CommunityModerationEvent;
use App\Entity\User;
use App\Repository\CommunityPublicationRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CommunityModeration
{
    public function __construct(
        private Connection $database,
        private CommunityPublicationRepository $publications,
        private CommunityPublicationService $publicationService,
        private EventDispatcherInterface $events,
        private CommunityNotificationWriter $notifications,
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {
    }

    public function decide(User $administrator, int $caseId, Action $action, ?\DateTimeImmutable $until): void
    {
        if ($administrator->getId() === null || !in_array('ROLE_ADMIN', $administrator->getRoles(), true)) {
            throw new AccessDeniedException();
        }
        $now = new \DateTimeImmutable();
        if ($action === Action::SuspendTemporary && ($until === null || $until <= $now)) {
            throw new \DomainException('Indique une date de fin dans le futur.');
        }
        $events = $this->database->transactional(function () use ($administrator, $caseId, $action, $until, $now): array {
            $memberId = $this->database->fetchOne('SELECT member_id FROM community_moderation_case WHERE id = ?', [$caseId]);
            if ($memberId === false || !$this->lockMember((int) $memberId)) {
                throw new \DomainException('Dossier indisponible.');
            }
            $memberId = (int) $memberId;
            $case = $this->database->fetchAssociative('SELECT * FROM community_moderation_case WHERE id = ? FOR UPDATE', [$caseId]);
            if ($case === false || ($case['resolved_at'] !== null && $action !== Action::LiftSuspension)) {
                throw new \DomainException('Ce dossier est déjà traité ou indisponible.');
            }
            if ($action === Action::Withdraw) {
                $publication = $case['target_type'] === 'publication' ? $this->publications->find((int) $case['target_id']) : null;
                if ($publication === null) {
                    throw new \DomainException('Publication indisponible.');
                }
                $this->publicationService->withdrawForModeration($publication);
            }
            $fingerprint = null;
            if ($action === Action::ResetAvatar) {
                $this->database->update('profile', ['avatar_filename' => null, 'google_avatar_url' => null], ['user_id' => $memberId]);
                $this->database->update('app_user', ['community_google_avatar_reset' => true], ['id' => $memberId]);
            } elseif ($action === Action::RequireName) {
                $name = $this->database->fetchOne('SELECT display_name FROM profile WHERE user_id = ? FOR UPDATE', [$memberId]);
                if ($name === false) {
                    throw new \DomainException('Ce membre n’a pas encore de pseudonyme à modifier.');
                }
                if ($this->database->fetchOne("SELECT id FROM community_moderation_decision WHERE member_id = ? AND action = 'require_name' AND ended_at IS NULL FOR UPDATE", [$memberId]) !== false) {
                    throw new \DomainException('Un changement de pseudonyme est déjà demandé.');
                }
                $fingerprint = $this->fingerprint((string) $name);
                $this->database->update('app_user', ['community_name_change_required' => true], ['id' => $memberId]);
            }

            $eventList = [];
            if ($action->isSuspension() || $action === Action::LiftSuspension) {
                $active = $this->database->fetchAssociative(
                    "SELECT id, case_id, ends_at FROM community_moderation_decision WHERE member_id = ?
                        AND action IN ('suspend_temporary', 'suspend_permanent') AND ended_at IS NULL FOR UPDATE",
                    [$memberId],
                );
                $expired = $active !== false && $active['ends_at'] !== null && new \DateTimeImmutable($active['ends_at']) <= $now;
                if ($action === Action::LiftSuspension && ($active === false || $expired)) {
                    throw new \DomainException('Aucune suspension active à lever.');
                }
                if ($active !== false) {
                    if ($action->isSuspension() && !$expired) {
                        throw new \DomainException('Lève la suspension en cours avant d’en appliquer une autre.');
                    }
                    $eventList[] = $this->endRestriction($memberId, $active, $expired ? new \DateTimeImmutable($active['ends_at']) : $now,
                        $expired ? 'sanction_expired' : 'sanction_lifted');
                }
                $this->database->update('app_user', [
                    'community_suspension_permanent' => (int) ($action === Action::SuspendPermanent),
                    'community_suspended_until' => $action === Action::SuspendTemporary ? $until->format('Y-m-d H:i:s') : null,
                ], ['id' => $memberId]);
            }
            if ($action->isSuspension() || $action === Action::RequireName) {
                $this->database->update('achievement_unlock', ['pending_share_suggestion' => 0], ['user_id' => $memberId]);
            }

            $openRestriction = $action->isSuspension() || $action === Action::RequireName;
            $retention = $openRestriction ? null : $now->modify($action === Action::Dismiss ? '+90 days' : '+12 months')->format('Y-m-d H:i:s');
            $this->database->insert('community_moderation_decision', [
                'member_id' => $memberId, 'administrator_id' => $administrator->getId(), 'case_id' => $caseId,
                'action' => $action->value, 'decided_at' => $now->format('Y-m-d H:i:s'),
                'ends_at' => $action === Action::SuspendTemporary ? $until->format('Y-m-d H:i:s') : null,
                'ended_at' => $openRestriction ? null : $now->format('Y-m-d H:i:s'), 'name_fingerprint' => $fingerprint, 'purge_at' => $retention,
            ]);
            $decisionId = (int) $this->database->lastInsertId();
            if ($case['resolved_at'] === null) {
                $this->database->update('community_moderation_case', [
                    'resolved_at' => $now->format('Y-m-d H:i:s'), 'resolution_id' => $decisionId, 'purge_at' => $retention,
                ], ['id' => $caseId]);
            }
            if ($action !== Action::Dismiss && $action !== Action::LiftSuspension) {
                $event = new CommunityModerationEvent($action === Action::Withdraw ? 'publication_withdrawn' : 'sanction_applied', $memberId, $caseId, $decisionId);
                $this->notifications->moderation($event);
                $eventList[] = $event;
            }

            return $eventList;
        });
        foreach ($events as $event) {
            $this->events->dispatch($event);
        }
    }

    /** Called inside the profile write transaction, after the new pseudonym has been saved. */
    public function acceptChangedName(int $memberId, string $displayName): ?CommunityModerationEvent
    {
        if (!$this->database->isTransactionActive()) {
            throw new \LogicException('Le changement de pseudonyme doit rejoindre la transaction de profil.');
        }
        $decision = $this->database->fetchAssociative(
            "SELECT id, case_id, action, name_fingerprint FROM community_moderation_decision
                WHERE member_id = ? AND action = 'require_name' AND ended_at IS NULL FOR UPDATE",
            [$memberId],
        );
        if ($decision === false || trim($displayName) === '' || $this->fingerprint($displayName) === $decision['name_fingerprint']) {
            return null;
        }
        $this->database->update('app_user', ['community_name_change_required' => 0], ['id' => $memberId]);

        return $this->endRestriction($memberId, $decision, new \DateTimeImmutable(), 'sanction_lifted');
    }

    public function clean(\DateTimeImmutable $now): int
    {
        $date = $now->format('Y-m-d H:i:s');
        $expired = $this->database->fetchAllAssociative(
            "SELECT id, member_id FROM community_moderation_decision WHERE action = 'suspend_temporary' AND ended_at IS NULL AND ends_at <= ?",
            [$date],
        );
        foreach ($expired as $candidate) {
            $event = $this->database->transactional(function () use ($candidate, $date): ?CommunityModerationEvent {
                $memberId = (int) $candidate['member_id'];
                if (!$this->lockMember($memberId)) {
                    return null;
                }
                $decision = $this->database->fetchAssociative('SELECT id, case_id, ends_at FROM community_moderation_decision
                    WHERE id = ? AND ended_at IS NULL AND ends_at <= ? FOR UPDATE', [$candidate['id'], $date]);
                if ($decision === false) {
                    return null;
                }
                $this->database->update('app_user', ['community_suspended_until' => null], ['id' => $memberId]);

                return $this->endRestriction($memberId, $decision, new \DateTimeImmutable($decision['ends_at']), 'sanction_expired');
            });
            if ($event !== null) {
                $this->events->dispatch($event);
            }
        }

        return $this->database->transactional(fn (): int =>
            $this->database->executeStatement("DELETE FROM community_notification WHERE kind = 'reaction' AND created_at <= ?", [$now->modify('-90 days')->format('Y-m-d H:i:s')])
            + $this->database->executeStatement('DELETE FROM community_moderation_case WHERE purge_at <= ?', [$date])
            + $this->database->executeStatement('DELETE FROM community_moderation_decision WHERE purge_at <= ?', [$date])
            + $this->database->executeStatement("DELETE FROM community_report_uniqueness WHERE target_type = 'publication'
                AND NOT EXISTS (SELECT 1 FROM community_publication WHERE id = community_report_uniqueness.target_id)")
            + $this->database->executeStatement('DELETE FROM community_moderation_case WHERE resolved_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM community_report WHERE case_id = community_moderation_case.id)'));
    }

    private function lockMember(int $memberId): bool
    {
        return $this->database->fetchOne('SELECT id FROM app_user WHERE id = ? FOR UPDATE', [$memberId]) !== false;
    }

    /** @param array<string, mixed> $decision */
    private function endRestriction(int $memberId, array $decision, \DateTimeImmutable $date, string $event): CommunityModerationEvent
    {
        $purgeAt = $date->modify('+12 months')->format('Y-m-d H:i:s');
        $this->database->update('community_moderation_decision', [
            'ended_at' => $date->format('Y-m-d H:i:s'), 'purge_at' => $purgeAt, 'name_fingerprint' => null,
        ], ['id' => $decision['id']]);
        $this->database->update('community_moderation_case', ['purge_at' => $purgeAt], ['resolution_id' => $decision['id']]);

        $ended = new CommunityModerationEvent($event, $memberId, $decision['case_id'] === null ? null : (int) $decision['case_id'], (int) $decision['id']);
        if (($decision['action'] ?? null) !== 'require_name') {
            $this->notifications->moderation($ended);
        }

        return $ended;
    }

    private function fingerprint(string $name): string
    {
        $normalized = \Normalizer::normalize(mb_convert_case(trim($name), MB_CASE_FOLD), \Normalizer::FORM_KC);

        return hash_hmac('sha256', $normalized === false ? trim($name) : $normalized, $this->secret);
    }
}
