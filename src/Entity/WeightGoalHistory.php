<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WeightGoalHistoryRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WeightGoalHistoryRepository::class)]
#[ORM\Index(name: 'idx_weight_goal_owner_current', columns: ['owner_id', 'is_current'])]
#[ORM\UniqueConstraint(name: 'uniq_weight_goal_milestone', columns: ['milestone_id'])]
class WeightGoalHistory
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $achievedAt = null;

    #[ORM\Column]
    private bool $wasAchieved = false;

    #[ORM\Column(name: 'is_current')]
    private bool $current = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $shareable = true;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private readonly User $owner,
        #[ORM\OneToOne]
        #[ORM\JoinColumn(onDelete: 'SET NULL')]
        private ?Milestone $milestone,
        #[ORM\Column]
        private readonly bool $intermediate,
        #[ORM\Column]
        private float $targetWeight,
        #[ORM\Column]
        private int $direction,
        #[ORM\Column(nullable: true)]
        private ?\DateTimeImmutable $eligibleFrom = null,
    ) {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $this->id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public function getId(): string { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getMilestone(): ?Milestone { return $this->milestone; }
    public function isIntermediate(): bool { return $this->intermediate; }
    public function getTargetWeight(): float { return $this->targetWeight; }
    public function getDirection(): int { return $this->direction; }
    public function getEligibleFrom(): ?\DateTimeImmutable { return $this->eligibleFrom; }
    public function getAchievedAt(): ?\DateTimeImmutable { return $this->achievedAt; }
    public function wasAchieved(): bool { return $this->wasAchieved; }
    public function isCurrent(): bool { return $this->current; }
    public function isShareable(): bool { return $this->shareable; }

    public function revise(float $targetWeight, int $direction, ?\DateTimeImmutable $eligibleFrom): void
    {
        if ($this->achievedAt !== null) {
            return;
        }
        $this->targetWeight = $targetWeight;
        $this->direction = $direction;
        $this->eligibleFrom = $eligibleFrom;
    }

    public function recordEvidence(?\DateTimeImmutable $date): void
    {
        $this->achievedAt = $date;
        $this->wasAchieved = $this->wasAchieved || $date !== null;
        $this->milestone?->setAchievedAt($date);
    }

    public function archive(): void
    {
        $this->current = false;
        $this->milestone = null;
    }

    public function reconnectMilestone(Milestone $milestone): void
    {
        $this->milestone = $milestone;
        $this->current = true;
        $milestone->setAchievedAt($this->achievedAt);
    }

    public function reconnectFinalGoal(): void
    {
        if ($this->intermediate) {
            throw new \LogicException('Un jalon ne peut pas être rétabli comme objectif final.');
        }
        $this->current = true;
    }

    public function markUnshareable(): void
    {
        $this->shareable = false;
    }
}
