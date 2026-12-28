<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\ReleaseHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReleaseHistoryTest extends TestCase
{
    public function testCurrentVersionComesFromTheNewestPublication(): void
    {
        $entries = [
            ['version' => '1.2.0', 'publishedAt' => '2024-03-01'],
            ['version' => '1.0.0', 'publishedAt' => null],
            ['version' => '1.1.0', 'publishedAt' => '2024-02-29', 'title' => 'Un titre', 'summary' => 'Un résumé',
                'changes' => ['features' => [], 'security' => ['Une amélioration']]],
        ];
        $this->withHistory($entries, static function (ReleaseHistory $history): void {
            self::assertSame('1.2.0', $history->currentVersion());
            self::assertSame(['1.2.0', '1.1.0', '1.0.0'], array_column($history->entries(), 'version'));
            self::assertEquals([
                'version' => '1.1.0', 'publishedAt' => '2024-02-29',
                'title' => 'Un titre', 'summary' => 'Un résumé', 'changes' => ['security' => ['Une amélioration']],
            ], $history->entries()[1]);
            self::assertSame([], $history->entries()[0]['changes']);
        });
    }

    #[DataProvider('invalidEntries')]
    public function testInvalidHistoryIsRejected(array $entries): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->withHistory($entries, static fn (ReleaseHistory $history): array => $history->entries());
    }

    public static function invalidEntries(): iterable
    {
        $valid = ['version' => '1.0.0', 'publishedAt' => '2024-02-29'];
        yield 'duplicate' => [[$valid, $valid]];
        yield 'missing date' => [[['version' => '1.0.0']]];
        yield 'invalid date' => [[['version' => '1.0.0', 'publishedAt' => '2025-02-29']]];
        yield 'two undated releases' => [[['version' => '1.1.0', 'publishedAt' => null], ['version' => '1.0.0', 'publishedAt' => null]]];
        yield 'invalid version' => [[['version' => '01.0.0', 'publishedAt' => null]]];
        yield 'unknown category' => [[$valid + ['changes' => ['other' => ['Une note']]]]];
        yield 'invalid note' => [[$valid + ['changes' => ['features' => [1]]]]];
        yield 'invalid English note' => [[$valid + ['translations' => ['en' => ['changes' => ['features' => [1]]]]]]];
        yield 'inconsistent chronology' => [[$valid, ['version' => '2.0.0', 'publishedAt' => '2024-02-28']]];
    }

    private function withHistory(array $entries, callable $test): void
    {
        $path = tempnam(sys_get_temp_dir(), 'weight-releases-');
        self::assertIsString($path);
        try {
            file_put_contents($path, json_encode($entries, JSON_THROW_ON_ERROR));
            $test(new ReleaseHistory($path));
        } finally {
            unlink($path);
        }
    }
}
