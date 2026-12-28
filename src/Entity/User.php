<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[UniqueEntity(fields: ['email'], message: 'Un compte utilise déjà cette adresse e-mail.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    private string $email = '';

    /** @var list<string> */
    #[ORM\Column]
    private array $roles = [];

    #[ORM\Column(nullable: true)]
    private ?string $password = null;

    #[ORM\Column]
    private bool $emailVerified = false;

    #[ORM\Column]
    private bool $darkModeEnabled = false;

    #[ORM\Column(length: 12, options: ['default' => 'enabled'])]
    private string $achievementMode = 'enabled';

    #[ORM\Embedded(class: CommunityPreferences::class, columnPrefix: 'community_')]
    private CommunityPreferences $communityPreferences;

    #[ORM\Column(options: ['default' => false])]
    private bool $communityGoogleAvatarReset = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $communityNameChangeRequired = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $communitySuspensionPermanent = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $communitySuspendedUntil = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $notificationsEnabled = false;

    #[ORM\Column(length: 20, options: ['default' => 'weekly'])]
    private string $notificationFrequency = 'weekly';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastNotificationSentAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $suspendedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $suspensionReason = null;

    #[ORM\OneToOne(mappedBy: 'user', targetEntity: Profile::class)]
    private ?Profile $profile = null;

    /** @var Collection<int, UserIdentity> */
    #[ORM\OneToMany(targetEntity: UserIdentity::class, mappedBy: 'user', cascade: ['persist'], orphanRemoval: true)]
    private Collection $identities;

    /** @var Collection<int, PushSubscription> */
    #[ORM\OneToMany(targetEntity: PushSubscription::class, mappedBy: 'user', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $pushSubscriptions;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->communityPreferences = new CommunityPreferences();
        $this->identities = new ArrayCollection();
        $this->pushSubscriptions = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): string { return $this->email; }
    public function setEmail(string $email): static { $this->email = mb_strtolower(trim($email)); return $this; }
    public function getUserIdentifier(): string { return $this->email; }
    public function getRoles(): array { return array_values(array_unique([...$this->roles, 'ROLE_USER'])); }
    public function setRoles(array $roles): static { $this->roles = $roles; return $this; }
    public function getPassword(): ?string { return $this->password; }
    public function setPassword(?string $password): static { $this->password = $password; return $this; }
    public function eraseCredentials(): void {}
    public function isEmailVerified(): bool { return $this->emailVerified; }
    public function setEmailVerified(bool $emailVerified): static { $this->emailVerified = $emailVerified; return $this; }
    public function isDarkModeEnabled(): bool { return $this->darkModeEnabled; }

    public function getAchievementMode(): string
    {
        return $this->achievementMode;
    }

    public function getCommunityPreferences(): CommunityPreferences
    {
        return $this->communityPreferences;
    }

    public function setAchievementMode(string $achievementMode): void
    {
        if (!in_array($achievementMode, ['enabled', 'silent', 'hidden'], true)) {
            throw new \InvalidArgumentException('Mode des succès invalide.');
        }

        $this->achievementMode = $achievementMode;
    }

    public function isCommunityAccessRestricted(): bool
    {
        return $this->communityNameChangeRequired || $this->communitySuspensionPermanent
            || ($this->communitySuspendedUntil !== null && $this->communitySuspendedUntil > new \DateTimeImmutable());
    }

    public function isCommunityNameChangeRequired(): bool
    {
        return $this->communityNameChangeRequired;
    }

    public function isCommunityGoogleAvatarReset(): bool
    {
        return $this->communityGoogleAvatarReset;
    }
    public function setDarkModeEnabled(bool $darkModeEnabled): static { $this->darkModeEnabled = $darkModeEnabled; return $this; }
    public function isNotificationsEnabled(): bool { return $this->notificationsEnabled; }
    public function setNotificationsEnabled(bool $notificationsEnabled): static { $this->notificationsEnabled = $notificationsEnabled; return $this; }
    public function getNotificationFrequency(): string { return $this->notificationFrequency; }
    public function setNotificationFrequency(string $notificationFrequency): static { $this->notificationFrequency = $notificationFrequency; return $this; }
    public function getLastNotificationSentAt(): ?\DateTimeImmutable { return $this->lastNotificationSentAt; }
    public function markNotificationSentAt(\DateTimeImmutable $sentAt): static { $this->lastNotificationSentAt = $sentAt; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getLastLoginAt(): ?\DateTimeImmutable { return $this->lastLoginAt; }
    public function markLoginNow(): void { $this->lastLoginAt = new \DateTimeImmutable(); }
    public function isSuspended(): bool { return $this->suspendedAt !== null; }
    public function getSuspendedAt(): ?\DateTimeImmutable { return $this->suspendedAt; }
    public function getSuspensionReason(): ?string { return $this->suspensionReason; }
    public function suspend(?string $reason = null): static
    {
        $this->suspendedAt = new \DateTimeImmutable();
        $this->suspensionReason = ($trimmedReason = trim((string) $reason)) !== '' ? $trimmedReason : null;

        return $this;
    }
    public function reactivate(): static
    {
        $this->suspendedAt = null;
        $this->suspensionReason = null;

        return $this;
    }
    public function getProfile(): ?Profile { return $this->profile; }
    public function setProfile(?Profile $profile): static { $this->profile = $profile; if ($profile?->getUser() !== $this) { $profile?->setUser($this); } return $this; }
    /** @return Collection<int, UserIdentity> */
    public function getIdentities(): Collection { return $this->identities; }
    public function addIdentity(UserIdentity $identity): static { if (!$this->identities->contains($identity)) { $this->identities->add($identity); $identity->setUser($this); } return $this; }
    /** @return Collection<int, PushSubscription> */
    public function getPushSubscriptions(): Collection { return $this->pushSubscriptions; }
    public function addPushSubscription(PushSubscription $pushSubscription): static
    {
        if (!$this->pushSubscriptions->contains($pushSubscription)) {
            $this->pushSubscriptions->add($pushSubscription);
            $pushSubscription->setUser($this);
        }

        return $this;
    }
}
