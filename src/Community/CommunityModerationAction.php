<?php

declare(strict_types=1);

namespace App\Community;

enum CommunityModerationAction: string
{
    case Dismiss = 'dismiss';
    case Withdraw = 'withdraw';
    case ResetAvatar = 'reset_avatar';
    case RequireName = 'require_name';
    case SuspendTemporary = 'suspend_temporary';
    case SuspendPermanent = 'suspend_permanent';
    case LiftSuspension = 'lift_suspension';

    public function label(): string
    {
        return match ($this) {
            self::Dismiss => 'Classer sans suite',
            self::Withdraw => 'Retirer la publication',
            self::ResetAvatar => 'Réinitialiser l’avatar',
            self::RequireName => 'Exiger un nouveau pseudonyme',
            self::SuspendTemporary => 'Suspendre temporairement',
            self::SuspendPermanent => 'Suspendre définitivement',
            self::LiftSuspension => 'Lever la suspension',
        };
    }

    public function isSuspension(): bool
    {
        return $this === self::SuspendPermanent || $this === self::SuspendTemporary;
    }
}
