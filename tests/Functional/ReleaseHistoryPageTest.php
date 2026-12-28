<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Kernel;
use App\Service\ReleaseHistory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReleaseHistoryPageTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testTheJournalIsPublicAndIdentifiesTheCurrentRelease(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/versions');
        $history = self::getContainer()->get(ReleaseHistory::class);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Historique des versions');
        self::assertSame('1.2.0', $history->currentVersion());
        self::assertSelectorTextContains('article:first-of-type h2', 'Espace communautaire');
        self::assertSelectorTextContains('article:first-of-type details[lang="en"]', 'Community space');
        self::assertSelectorCount(5, 'article:first-of-type details[lang="en"] li');
        self::assertSelectorTextContains('article h2', $history->currentVersion());
        self::assertSelectorTextContains('article header', 'Version actuelle');
        self::assertSame(1, count(array_filter(
            $crawler->filter('article header')->extract(['_text']),
            static fn (string $heading): bool => str_contains($heading, 'Version actuelle'),
        )));
        self::assertSelectorExists('.public-page-navigation a[href="/"]');
        foreach ($history->entries() as $index => $release) {
            $article = $crawler->filter('article')->eq($index);
            self::assertStringContainsString($release['version'], $article->filter('h2')->text());
            self::assertSame($release['publishedAt'], $article->filter('time')->count() ? $article->filter('time')->attr('datetime') : null);
            $expectedLabels = array_values(array_intersect_key(ReleaseHistory::CATEGORIES, $release['changes']));
            self::assertSame($expectedLabels, $article->filter('h3')->extract(['_text']));
        }
    }

    public function testThePageRendersOptionalInformationAndSkipsMissingSections(): void
    {
        $client = self::createClient();
        $fixture = tempnam(sys_get_temp_dir(), 'weight-releases-page-');
        self::assertIsString($fixture);
        try {
            file_put_contents($fixture, json_encode([
                ['version' => '1.0.0', 'publishedAt' => '2024-02-29'],
                ['version' => '1.1.1', 'publishedAt' => '2024-02-29', 'title' => 'Titre exemple', 'summary' => 'Résumé exemple',
                    'changes' => ['fixes' => ['Correction exemple'], 'features' => []]],
                ['version' => '1.1.0', 'publishedAt' => '2024-02-29'],
            ], JSON_THROW_ON_ERROR));
            self::getContainer()->set(ReleaseHistory::class, new ReleaseHistory($fixture));
            $crawler = $client->request('GET', '/versions');

            self::assertResponseIsSuccessful();
            $latest = $crawler->filter('article')->first();
            self::assertSame(['Version 1.1.1 · Titre exemple', 'Version 1.1.0', 'Version 1.0.0'], $crawler->filter('article h2')->extract(['_text']));
            self::assertStringContainsString('Version actuelle', $latest->filter('header')->text());
            self::assertSame('29/02/2024', $latest->filter('time')->text());
            self::assertStringContainsString('Résumé exemple', $latest->text());
            self::assertSame(['Corrections'], $latest->filter('h3')->extract(['_text']));
            self::assertStringContainsString('Correction exemple', $latest->filter('li')->text());
            foreach ([1, 2] as $previousIndex) {
                $previous = $crawler->filter('article')->eq($previousIndex);
                self::assertStringNotContainsString('Version actuelle', $previous->filter('header')->text());
                self::assertSame('29/02/2024', $previous->filter('time')->text());
                self::assertCount(0, $previous->filter('section'));
            }
        } finally {
            unlink($fixture);
        }
    }
}
