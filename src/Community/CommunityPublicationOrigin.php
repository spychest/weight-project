<?php

declare(strict_types=1);

namespace App\Community;

enum CommunityPublicationOrigin
{
    case LiveEvent;
    case BackupRestore;
    case HistoricalBackfill;
    case PreferenceChange;
    case CommunityReactivation;
}
