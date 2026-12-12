<?php

declare(strict_types=1);

namespace App\Service\Discovery;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** @phpstan-import-type GuideState from DiscoveryGuide */
final class DiscoveryBackup
{
    public function __construct(
        private readonly DiscoveryGuide $guide,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function export(User $user): ?array
    {
        $userId = $user->getId();
        if ($userId === null) {
            return null;
        }

        $snapshot = $this->guide->snapshot($user);
        $snapshot['signature'] = $this->signature($snapshot, $userId);

        return $snapshot;
    }

    /** @return GuideState|null */
    public function validate(mixed $data, ?int $userId): ?array
    {
        if ($data === null) {
            return null;
        }
        if ($userId === null || !is_array($data) || !is_string($data['signature'] ?? null)) {
            throw new \InvalidArgumentException('La section Mes premiers pas est invalide.');
        }
        $signature = $data['signature'];
        unset($data['signature']);
        if (!hash_equals($this->signature($data, $userId), $signature)
            || !is_bool($data['hidden'] ?? null) || !is_bool($data['initialized'] ?? null)
            || !is_int($data['accessible'] ?? null) || !isset(DiscoveryCatalog::STAGES[$data['accessible']])) {
            throw new \InvalidArgumentException('La section Mes premiers pas est invalide ou ne correspond pas à ce compte.');
        }

        foreach (['ignored', 'evidence'] as $field) {
            if (!is_array($data[$field] ?? null) || !array_is_list($data[$field]) || count($data[$field]) > count(DiscoveryCatalog::MISSIONS)) {
                throw new \InvalidArgumentException('La liste des missions du guide est invalide.');
            }
            foreach ($data[$field] as $mission) {
                if (!is_string($mission) || !isset(DiscoveryCatalog::MISSIONS[$mission])) {
                    throw new \InvalidArgumentException('Une mission du guide est inconnue.');
                }
            }
            if (count(array_unique($data[$field])) !== count($data[$field])) {
                throw new \InvalidArgumentException('Une mission du guide est en double.');
            }
        }

        $finishedAt = $data['finishedAt'] ?? null;
        if ($finishedAt !== null) {
            $date = is_string($finishedAt) && !str_contains($finishedAt, "\0")
                ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $finishedAt)
                : false;
            if ($date === false || $date->format('Y-m-d H:i:s') !== $finishedAt || $data['accessible'] !== count(DiscoveryCatalog::STAGES)) {
                throw new \InvalidArgumentException('La confirmation de fin du guide est invalide.');
            }
        }

        return $data;
    }

    /** @param array<string, mixed> $snapshot */
    private function signature(array $snapshot, int $userId): string
    {
        return hash_hmac('sha256', "weight-project-discovery:$userId\n".json_encode($snapshot, JSON_THROW_ON_ERROR), $this->secret);
    }
}
