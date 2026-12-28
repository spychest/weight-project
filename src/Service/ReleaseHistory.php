<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type ReleaseNotes array{title?: string, summary?: string, changes: array<string, list<string>>}
 * @phpstan-type Release array{version: string, publishedAt: ?string, title?: string, summary?: string, changes: array<string, list<string>>, translations?: array{en: ReleaseNotes}}
 */
final class ReleaseHistory
{
    public const CATEGORIES = [
        'features' => 'Nouveautés',
        'improvements' => 'Améliorations',
        'fixes' => 'Corrections',
        'security' => 'Sécurité',
        'performance' => 'Performances',
        'removals' => 'Suppressions',
    ];

    /** @var non-empty-list<Release>|null */
    private ?array $entries = null;

    public function __construct(#[Autowire('%kernel.project_dir%/resources/releases.json')] private readonly string $historyPath)
    {
    }

    public function currentVersion(): string
    {
        return $this->entries()[0]['version'];
    }

    /** @return non-empty-list<Release> */
    public function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $contents = file_get_contents($this->historyPath);
        if ($contents === false) {
            throw new \RuntimeException('Journal des versions introuvable.');
        }
        $entries = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($entries) || !array_is_list($entries) || $entries === []) {
            throw new \UnexpectedValueException('Le journal doit contenir au moins une version.');
        }

        $normalized = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new \UnexpectedValueException('Entrée du journal invalide.');
            }
            $release = $this->validateEntry($entry);
            if (isset($normalized[$release['version']])) {
                throw new \UnexpectedValueException('Numéro de version en double.');
            }
            $normalized[$release['version']] = $release;
        }
        $sorted = array_values($normalized);
        usort($sorted, static fn (array $first, array $second): int =>
            strcmp($second['publishedAt'] ?? '', $first['publishedAt'] ?? '')
            ?: version_compare($second['version'], $first['version'])
        );
        foreach ($sorted as $index => $release) {
            if ($release['publishedAt'] === null && $index !== array_key_last($sorted)) {
                throw new \UnexpectedValueException('Seule la version initiale peut avoir une date inconnue.');
            }
            if ($index > 0 && version_compare($sorted[$index - 1]['version'], $release['version'], '<=')) {
                throw new \UnexpectedValueException('La chronologie doit suivre les numéros de version.');
            }
        }

        return $this->entries = $sorted;
    }

    /** @param array<array-key, mixed> $entry
     *  @return Release
     */
    private function validateEntry(array $entry): array
    {
        $version = $entry['version'] ?? null;
        if (!is_string($version) || !preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\z/', $version)) {
            throw new \UnexpectedValueException('Numéro de version invalide.');
        }
        $date = $entry['publishedAt'] ?? null;
        if (!array_key_exists('publishedAt', $entry)
            || ($date !== null && (!is_string($date) || !$this->isValidDate($date)))) {
            throw new \UnexpectedValueException('Date de publication invalide.');
        }

        $release = ['version' => $version, 'publishedAt' => $date] + $this->validateNotes($entry);
        if (array_key_exists('translations', $entry)) {
            $translations = $entry['translations'];
            if (!is_array($translations) || array_keys($translations) !== ['en'] || !is_array($translations['en'])) {
                throw new \UnexpectedValueException('Traduction de version invalide.');
            }
            $release['translations'] = ['en' => $this->validateNotes($translations['en'])];
        }

        return $release;
    }

    /** @param array<array-key, mixed> $entry
     *  @return ReleaseNotes
     */
    private function validateNotes(array $entry): array
    {
        $notes = ['changes' => []];
        foreach (['title', 'summary'] as $field) {
            if (array_key_exists($field, $entry)) {
                if (!is_string($entry[$field]) || trim($entry[$field]) === '') {
                    throw new \UnexpectedValueException('Texte de version invalide.');
                }
                $notes[$field] = $entry[$field];
            }
        }
        $changes = array_key_exists('changes', $entry) ? $entry['changes'] : [];
        if (!is_array($changes)) {
            throw new \UnexpectedValueException('Liste de changements invalide.');
        }
        foreach ($changes as $category => $items) {
            if (!isset(self::CATEGORIES[$category]) || !is_array($items) || !array_is_list($items)) {
                throw new \UnexpectedValueException('Catégorie de changements invalide.');
            }
            foreach ($items as $item) {
                if (!is_string($item) || trim($item) === '') {
                    throw new \UnexpectedValueException('Description de changement invalide.');
                }
                $notes['changes'][$category][] = $item;
            }
        }

        return $notes;
    }

    private function isValidDate(string $date): bool
    {
        if (!preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts)) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
