<?php

declare(strict_types=1);

namespace App\Community;

enum CommunityReportReason: string
{
    case Offensive = 'offensive';
    case SexualOrViolent = 'sexual_or_violent';
    case DangerousForHealth = 'dangerous_for_health';
    case Spam = 'spam';
    case Impersonation = 'impersonation';
    case PrivateData = 'private_data';
    case Other = 'other';

    public function appliesTo(string $targetType): bool
    {
        return match ($this) {
            self::DangerousForHealth => $targetType === 'publication',
            self::Impersonation => $targetType === 'profile',
            default => true,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Offensive => 'Contenu offensant ou discriminatoire',
            self::SexualOrViolent => 'Contenu sexuel ou violent',
            self::DangerousForHealth => 'Contenu dangereux pour la santé',
            self::Spam => 'Publicité ou spam',
            self::Impersonation => 'Usurpation d’identité',
            self::PrivateData => 'Divulgation de données personnelles',
            self::Other => 'Autre',
        };
    }
}
