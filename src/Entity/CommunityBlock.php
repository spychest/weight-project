<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_community_block_members', columns: ['blocker_id', 'blocked_id'])]
#[ORM\Index(name: 'idx_community_block_blocked', columns: ['blocked_id', 'blocker_id'])]
class CommunityBlock
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private readonly User $blocker,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private readonly User $blocked,
    ) {
        if ($blocker === $blocked || ($blocker->getId() !== null && $blocker->getId() === $blocked->getId())) {
            throw new \DomainException('Un membre ne peut pas se bloquer lui-même.');
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBlocker(): User
    {
        return $this->blocker;
    }

    public function getBlocked(): User
    {
        return $this->blocked;
    }
}
