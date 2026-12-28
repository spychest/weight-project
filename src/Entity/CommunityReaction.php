<?php

declare(strict_types=1);

namespace App\Entity;

use App\Community\CommunityReactionType;
use App\Repository\CommunityReactionRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CommunityReactionRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_community_reaction_type', columns: ['publication_id', 'user_id', 'type'])]
#[ORM\Index(name: 'idx_community_reaction_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_community_reaction_details', columns: ['publication_id', 'type', 'id'])]
class CommunityReaction
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reactedAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private readonly CommunityPublication $publication,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private readonly User $user,
        #[ORM\Column(length: 12)]
        private readonly CommunityReactionType $type,
    ) {
        $this->reactedAt = new \DateTimeImmutable();
        if ($publication->getAuthor() === $user
            || ($user->getId() !== null && $publication->getAuthor()->getId() === $user->getId())) {
            throw new \DomainException('Un auteur ne peut pas réagir à sa publication.');
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getType(): CommunityReactionType
    {
        return $this->type;
    }

    public function getReactedAt(): ?\DateTimeImmutable
    {
        return $this->reactedAt;
    }
}
