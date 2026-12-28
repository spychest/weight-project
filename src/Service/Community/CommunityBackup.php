<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPreference;
use App\Entity\User;
use App\Entity\WeightGoalHistory;
use App\Repository\WeightGoalHistoryRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class CommunityBackup
{
    public function __construct(
        private WeightGoalHistoryRepository $history,
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {
    }

    /** @param array<mixed> $milestones
     *  @return array<string, mixed>|null
     */
    public function export(User $owner, array $milestones): ?array
    {
        if ($owner->getId() === null) {
            return null;
        }
        $preferences = [];
        foreach (CommunityPreference::cases() as $preference) {
            $preferences[$preference->value] = $owner->getCommunityPreferences()->isEnabled($preference);
        }
        $milestonePositions = [];
        foreach ($owner->getProfile()?->getMilestones()->toArray() ?? [] as $position => $milestone) {
            $milestonePositions[$milestone->getId()] = $position;
        }
        $goals = [];
        foreach ($this->history->forOwner($owner, forUpdate: false) as $goal) {
            $milestoneId = $goal->getMilestone()?->getId();
            $goals[$goal->getId()] = self::goalDefinition($goal) + [
                'current' => $goal->isCurrent(),
                'milestonePosition' => $milestoneId === null ? null : ($milestonePositions[$milestoneId] ?? null),
                'achievedAt' => $goal->getAchievedAt()?->format(DATE_ATOM),
                'wasAchieved' => $goal->wasAchieved(),
            ];
        }
        $snapshot = ['preferences' => $preferences, 'goals' => $goals];
        $snapshot['signature'] = $this->signature($owner->getId(), $snapshot, $milestones);

        return $snapshot;
    }

    /** @param array<mixed> $milestones
     *  @return array{preferences: array<string, bool>, goals: array<string, array<string, mixed>>}|null
     */
    public function validate(mixed $snapshot, ?int $ownerId, array $milestones): ?array
    {
        if ($snapshot === null) {
            return null;
        }
        if ($ownerId === null || !is_array($snapshot) || !is_string($snapshot['signature'] ?? null)) {
            throw new \InvalidArgumentException('La section communautaire de la sauvegarde est invalide.');
        }
        $signature = $snapshot['signature'];
        unset($snapshot['signature']);
        if (!hash_equals($this->signature($ownerId, $snapshot, $milestones), $signature)) {
            throw new \InvalidArgumentException('La section communautaire a été modifiée ou ne correspond pas à ce compte.');
        }
        foreach (CommunityPreference::cases() as $preference) {
            if (!is_bool($snapshot['preferences'][$preference->value] ?? null)) {
                throw new \InvalidArgumentException('Une préférence communautaire est invalide.');
            }
        }

        return ['preferences' => $snapshot['preferences'], 'goals' => $snapshot['goals']];
    }

    /** @return array{intermediate: bool, target: string, direction: int, eligibleFrom: ?string} */
    public static function goalDefinition(WeightGoalHistory $goal): array
    {
        return [
            'intermediate' => $goal->isIntermediate(),
            'target' => (string) $goal->getTargetWeight(),
            'direction' => $goal->getDirection(),
            'eligibleFrom' => $goal->getEligibleFrom()?->format('Y-m-d H:i:s'),
        ];
    }

    /** @param array<string, mixed> $snapshot
     *  @param array<mixed> $milestones
     */
    private function signature(int $id, array $snapshot, array $milestones): string
    {
        return hash_hmac('sha256', "weight-project-community-backup:v1:$id\n".json_encode([$snapshot, $milestones], JSON_THROW_ON_ERROR), $this->secret);
    }
}
