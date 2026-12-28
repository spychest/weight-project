<?php

declare(strict_types=1);

namespace App\Entity;

use App\Community\CommunityPublicationState;
use App\Community\CommunityPublicationType;
use App\Repository\CommunityPublicationRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CommunityPublicationRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_community_publication_source', columns: ['author_id', 'type', 'source_key'])]
#[ORM\Index(name: 'idx_community_publication_feed', columns: ['state', 'id'])]
#[ORM\Index(name: 'idx_community_publication_chronology', columns: ['state', 'published_at', 'id'])]
class CommunityPublication
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 12)]
    private CommunityPublicationState $state = CommunityPublicationState::Visible;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private readonly User $author,
        #[ORM\Column(length: 12)]
        private readonly CommunityPublicationType $type,
        #[ORM\Column(length: 40)]
        private readonly string $sourceKey,
    ) {
        $type->validateSourceKey($sourceKey);
        $this->publishedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getType(): CommunityPublicationType
    {
        return $this->type;
    }

    public function getSourceKey(): string
    {
        return $this->sourceKey;
    }

    public function getState(): CommunityPublicationState
    {
        return $this->state;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function hide(): void
    {
        if ($this->state === CommunityPublicationState::Visible) {
            $this->state = CommunityPublicationState::Hidden;
        }
    }

    public function reveal(): void
    {
        if ($this->state === CommunityPublicationState::Hidden) {
            $this->state = CommunityPublicationState::Visible;
        }
    }

    public function withdraw(): void
    {
        $this->state = CommunityPublicationState::Withdrawn;
        $this->publishedAt = null;
    }

    public function withdrawAdministratively(): void
    {
        $this->state = CommunityPublicationState::Moderated;
        $this->publishedAt = null;
    }
}
