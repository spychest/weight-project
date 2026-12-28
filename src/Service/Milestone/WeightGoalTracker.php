<?php

declare(strict_types=1);

namespace App\Service\Milestone;

use App\Community\CommunityPublicationOrigin;
use App\Community\CommunityPublicationType;
use App\Entity\Milestone;
use App\Entity\Profile;
use App\Entity\User;
use App\Entity\WeightEntry;
use App\Entity\WeightGoalHistory;
use App\Repository\MilestoneRepository;
use App\Repository\WeightGoalHistoryRepository;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityBackup;
use App\Service\Community\CommunityPublicationService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class WeightGoalTracker
{
    public function __construct(
        private EntityManagerInterface $manager,
        private WeightGoalHistoryRepository $history,
        private MilestoneRepository $milestones,
        private MilestoneService $milestoneService,
        private CommunityPublicationService $publications,
        private CommunityAccessPolicy $access,
    ) {
    }

    public function synchronizeFinalGoal(Profile $profile, bool $restoring = false): void
    {
        $owner = $profile->getUser();
        if ($owner === null) {
            return;
        }
        $current = $this->history->currentFinalGoal($owner);
        $target = $profile->getTargetWeight();
        $start = $profile->getStartingWeight();
        if ($target === null || $start === null) {
            $current?->archive();
            return;
        }
        $direction = $target <=> $start;
        if ($current !== null && $current->getTargetWeight() === $target && $current->getDirection() === $direction) {
            return;
        }
        $now = new \DateTimeImmutable();
        if ($current !== null && $current->getAchievedAt() === null && !$restoring) {
            $current->revise($target, $direction, $now);
            return;
        }
        $current?->archive();
        $goal = new WeightGoalHistory($owner, null, false, $target, $direction, $now);
        if ($restoring) {
            $goal->markUnshareable();
        }
        $this->manager->persist($goal);
    }

    public function synchronizeMilestone(Milestone $milestone): void
    {
        $owner = $milestone->getProfile()?->getUser();
        if ($owner === null) {
            return;
        }
        $goal = $this->history->forMilestone($milestone);
        $target = $milestone->getTargetValue();
        if ($goal?->getAchievedAt() !== null) {
            return;
        }
        if ($target === null || !$this->milestoneService->isWeightMilestone($milestone)) {
            $goal?->archive();
            return;
        }
        if ($goal === null) {
            $goal = new WeightGoalHistory($owner, $milestone, true, $target, -1, new \DateTimeImmutable('today'));
            $this->manager->persist($goal);
        } elseif ($goal->getTargetWeight() !== $target) {
            $goal->revise($target, -1, new \DateTimeImmutable('today'));
        }
    }

    /** @return array{milestones: int, suggestions: list<array{type: string, key: string}>} */
    public function afterMeasurement(Profile $profile, ?WeightEntry $measurement, bool $isNew): array
    {
        $result = ['milestones' => 0, 'suggestions' => []];
        $owner = $profile->getUser();
        if ($owner === null || $profile->getId() === null) {
            return $result;
        }
        $this->synchronizeFinalGoal($profile);
        foreach ($this->milestones->findForProfile($profile) as $milestone) {
            $this->synchronizeMilestone($milestone);
        }
        $this->manager->flush();

        $now = new \DateTimeImmutable();
        foreach ($this->history->forOwner($owner) as $goal) {
            $previous = $goal->getAchievedAt();
            if ($isNew && $previous !== null) {
                continue;
            }
            if (!$goal->isCurrent() && $previous === null) {
                continue;
            }
            if (!$goal->wasAchieved() && $measurement === null) {
                continue;
            }
            $evidence = $this->findEvidence($profile, $goal, $now);
            $evidenceDate = $evidence['date'] ?? null;
            if ($previous == $evidenceDate) {
                continue;
            }
            $goal->recordEvidence($evidenceDate);
            $type = $goal->isIntermediate() ? CommunityPublicationType::Milestone : CommunityPublicationType::FinalGoal;
            if ($evidence === null) {
                $this->manager->flush();
                $this->publications->invalidateSource($owner, $type, $goal->getId());
                continue;
            }
            if (!$isNew || !$goal->isCurrent() || $measurement?->getId() !== $evidence['id']) {
                continue;
            }
            $result['milestones'] += (int) $goal->isIntermediate();
            if (!$goal->isShareable()) {
                continue;
            }
            $this->manager->flush();
            $publication = $this->publications->publishAutomatically($owner, $type, $goal->getId(), CommunityPublicationOrigin::LiveEvent);
            if ($publication === null && $this->access->canSuggestSharing($owner)
                && $this->publications->preview($owner, $type, $goal->getId())['state'] === 'share') {
                $result['suggestions'][] = ['type' => $type->value, 'key' => $goal->getId()];
            }
        }
        $this->manager->flush();

        return $result;
    }

    public function lockOwner(User $owner): void
    {
        $this->manager->lock($owner, LockMode::PESSIMISTIC_WRITE);
    }

    public function archiveMilestone(Milestone $milestone): void
    {
        $this->history->forMilestone($milestone)?->archive();
    }

    /**
     * @param array<int, Milestone> $restoredMilestones
     * @param array<string, array<string, mixed>>|null $signedGoals
     */
    public function reconcileRestoredMilestones(Profile $profile, array $restoredMilestones, ?array $signedGoals = null): void
    {
        $owner = $profile->getUser();
        if ($owner === null) {
            return;
        }
        $existing = [];
        $signedMatches = [];
        foreach ($this->history->forOwner($owner) as $goal) {
            $saved = $signedGoals[$goal->getId()] ?? null;
            if ($goal->isIntermediate() && $saved !== null && $saved['current'] === true && is_int($saved['milestonePosition'])
                && array_intersect_key($saved, CommunityBackup::goalDefinition($goal)) === CommunityBackup::goalDefinition($goal)) {
                $signedMatches[$saved['milestonePosition']] = $goal;
            }
            $milestone = $goal->getMilestone();
            if ($milestone !== null) {
                $existing[$this->milestoneSignature($milestone)][] = $goal;
                $goal->archive();
            }
        }
        $incoming = [];
        foreach ($restoredMilestones as $position => $milestone) {
            $incoming[$this->milestoneSignature($milestone)][$position] = $milestone;
        }
        // Release the old associations before linking restored rows with Doctrine.
        $this->manager->flush();
        foreach ($incoming as $signature => $milestones) {
            foreach ($milestones as $position => $milestone) {
                $this->manager->persist($milestone);
                $matches = $existing[$signature] ?? [];
                if (isset($signedMatches[$position]) && $signedMatches[$position]->getTargetWeight() === $milestone->getTargetValue()
                    && $this->milestoneService->isWeightMilestone($milestone)) {
                    $signedMatches[$position]->reconnectMilestone($milestone);
                } elseif ($signedGoals === null && count($milestones) === 1 && count($matches) === 1) {
                    $matches[0]->reconnectMilestone($milestone);
                } elseif ($this->milestoneService->isWeightMilestone($milestone) && $milestone->getTargetValue() !== null) {
                    $goal = new WeightGoalHistory($owner, $milestone, true, $milestone->getTargetValue(), -1);
                    $goal->markUnshareable();
                    $goal->recordEvidence($milestone->getAchievedAt());
                    $this->manager->persist($goal);
                }
            }
        }
    }

    /** @param array<string, array<string, mixed>> $signedGoals */
    public function reconnectRestoredFinalGoal(Profile $profile, array $signedGoals): void
    {
        $owner = $profile->getUser();
        $target = $profile->getTargetWeight();
        $start = $profile->getStartingWeight();
        if ($owner === null || $target === null || $start === null) {
            return;
        }
        foreach ($this->history->forOwner($owner) as $goal) {
            $saved = $signedGoals[$goal->getId()] ?? null;
            if ($goal->isIntermediate() || $saved === null || $saved['current'] !== true || $goal->getTargetWeight() !== $target
                || $goal->getDirection() !== ($target <=> $start)
                || array_intersect_key($saved, CommunityBackup::goalDefinition($goal)) !== CommunityBackup::goalDefinition($goal)) {
                continue;
            }
            $current = $this->history->currentFinalGoal($owner);
            if ($current !== $goal) {
                $current?->archive();
                $goal->reconnectFinalGoal();
            }

            return;
        }
    }

    private function milestoneSignature(Milestone $milestone): string
    {
        return serialize([$milestone->getTitle(), $milestone->getDescription(), $milestone->getType(),
            $milestone->getTargetValue(), $milestone->getAchievedAt()?->format('Y-m-d H:i:s')]);
    }

    /** @return array{id: int, date: \DateTimeImmutable}|null */
    private function findEvidence(Profile $profile, WeightGoalHistory $goal, \DateTimeImmutable $now): ?array
    {
        $comparison = match ($goal->getDirection()) {
            -1 => '<=',
            1 => '>=',
            default => '=',
        };
        $parameters = [$profile->getId(), $goal->getTargetWeight(), $now->format('Y-m-d H:i:s')];
        $sql = "SELECT id, measured_at FROM weight_entry WHERE profile_id = ? AND weight $comparison ? AND measured_at <= ?";
        if ($goal->getEligibleFrom() !== null) {
            $sql .= ' AND measured_at >= ?';
            $parameters[] = $goal->getEligibleFrom()->format('Y-m-d H:i:s');
        }
        $row = $this->manager->getConnection()->fetchAssociative($sql.' ORDER BY measured_at, id LIMIT 1 FOR UPDATE', $parameters);

        return $row === false ? null : ['id' => (int) $row['id'], 'date' => new \DateTimeImmutable($row['measured_at'])];
    }
}
