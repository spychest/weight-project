<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Community\CommunityPreference;
use App\Community\CommunityPublicationOrigin;
use App\Command\RemoveUnsafeAchievementPublicationsCommand;
use App\Entity\User;
use App\Service\Achievement\AchievementBackfill;
use App\Service\Achievement\AchievementBackup;
use App\Service\Achievement\AchievementCatalog;
use App\Service\Achievement\AchievementService;
use App\Service\Achievement\AchievementView;
use App\Service\Community\CommunityAchievementSource;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;

final class CommunityAchievementShareTest extends WebTestCase
{
    public function testTheFiftyTwoReviewedCardsExposeOnlyTheApprovedFields(): void
    {
        self::bootKernel();
        $catalog = self::getContainer()->get(AchievementCatalog::class);
        $source = self::getContainer()->get(CommunityAchievementSource::class);
        self::assertCount(52, $catalog->all());
        foreach ($catalog->all() as $id => $definition) {
            $description = $id === 'google' ? 'Vous avez configuré une option de connexion.' : $definition['description'];
            $card = $source->card($id);
            self::assertSame(['label' => $definition['title'], 'illustration' => $definition['illustration'], 'description' => $description], $card, $id);
            self::assertDoesNotMatchRegularExpression('/\d\s*(?:kg|kcal|km|m\/s|%)/iu', $card['label'].' '.$card['description'], $id);
        }
        self::assertFalse($source->isInCatalog('ancien-succes'));
        self::assertSame(['label' => 'Succès débloqué', 'illustration' => 'images/achievements/hidden.svg'], $source->card('ancien-succes'));
    }

    public function testManualSharingAndLiveUnlocksRespectModeAndNeverReplayHistory(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $database = $manager->getConnection();
        $user = (new User())->setEmail('community-achievements-'.bin2hex(random_bytes(6)).'@example.test');
        $user->getCommunityPreferences()->set(CommunityPreference::AutoShareAchievements, true);
        $user->getCommunityPreferences()->set(CommunityPreference::NeverSuggestSharing, false);
        $manager->persist($user);
        $manager->flush();
        $id = $user->getId();
        $client->loginUser($user);
        $achievements = self::getContainer()->get(AchievementService::class);
        $publication = static fn (string $key): mixed => $database->fetchOne(
            "SELECT id FROM community_publication WHERE author_id = ? AND type = 'achievement' AND source_key = ?", [$id, $key],
        );
        $managedUser = static fn (): User => $manager->find(User::class, $id);
        try {
            self::getContainer()->get(AchievementBackfill::class)->initialize($user);
            self::assertFalse($publication('registered'));
            $achievements->save($user, ['dark-mode'], communityOrigin: CommunityPublicationOrigin::PreferenceChange);
            self::assertFalse($publication('dark-mode'));
            $database->transactional(function () use ($user): void {
                self::getContainer()->get(AchievementBackup::class)->restore($user, [
                    'mode' => 'enabled', 'progress' => [], 'unlocks' => ['avatar' => '2024-01-01 12:00:00'],
                ]);
            });
            self::assertFalse($publication('avatar'));
            $achievements->browserOrExportAction($user, 'report-pdf');
            self::assertNotFalse($publication('report-pdf'));
            $achievements->browserOrExportAction($user, 'reminders', CommunityPublicationOrigin::PreferenceChange);
            self::assertFalse($publication('reminders'));

            $url = '/community/publications/source/achievement/';
            $client->request('GET', $url.'weights-1');
            self::assertResponseStatusCodeSame(404);
            $page = $client->request('GET', '/mes-succes?etat=unlocked');
            self::assertResponseIsSuccessful();
            $preview = $client->click($page->filter('a[href*="/achievement/registered"]')->link());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', 'On commence déjà ?');
            self::assertSelectorTextSame('.community-achievement-description', 'Vous avez finalisé votre inscription.');
            $confirmation = $preview->selectButton('Confirmer le partage')->form();
            $client->submit($confirmation);
            self::assertResponseStatusCodeSame(303);
            $client->submit($confirmation);
            self::assertResponseStatusCodeSame(303);
            $live = $managedUser();
            $achievements->changeMode($live, 'silent');
            $achievements->browserOrExportAction($live, 'recipe-pdf');
            $firstPublication = $publication('recipe-pdf');
            self::assertNotFalse($firstPublication);
            $achievements->browserOrExportAction($live, 'recipe-pdf');
            self::assertSame($firstPublication, $publication('recipe-pdf'));
            self::assertSame([], self::getContainer()->get(AchievementView::class)->consumeToasts($live));

            $achievements->changeMode($live, 'hidden');
            $achievements->browserOrExportAction($live, 'discord');
            self::assertFalse($publication('discord'));
            $client->request('GET', $url.'discord');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/community/publications/'.$firstPublication);
            self::assertResponseIsSuccessful();

            $live = $managedUser();
            $achievements->changeMode($live, 'enabled');
            $achievements->browserOrExportAction($live, 'discord');
            self::assertFalse($publication('discord'));
            $live->getCommunityPreferences()->set(CommunityPreference::AutoShareAchievements, false);
            $manager->flush();
            $achievements->browserOrExportAction($live, 'pwa');
            $toasts = self::getContainer()->get(AchievementView::class)->consumeToasts($live);
            self::assertCount(1, $toasts);
            self::assertStringContainsString('/achievement/pwa', $toasts[0]['shareUrl']);
            $live->getCommunityPreferences()->set(CommunityPreference::NeverSuggestSharing, true);
            $manager->flush();
            $achievements->browserOrExportAction($live, 'backup-json');
            $toasts = self::getContainer()->get(AchievementView::class)->consumeToasts($live);
            self::assertArrayNotHasKey('shareUrl', $toasts[0]);

            $detail = $client->request('GET', '/community/publications/'.$firstPublication.'?format=html');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('.community-accomplishment h2 + .community-achievement-description', 'Vous avez téléchargé une recette en PDF.');
            $client->submit($detail->selectButton('Confirmer le retrait')->form());
            self::assertResponseRedirects('/mes-succes', 303);
            $client->request('GET', $url.'recipe-pdf');
            self::assertSame('already_shared', json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['state']);
            self::assertSame(1, (int) $database->fetchOne('SELECT COUNT(*) FROM achievement_unlock WHERE user_id = ? AND achievement_id = ?', [$id, 'recipe-pdf']));

            $historicalId = 'ancien-succes';
            $achievements->insertUnlock((int) $id, $historicalId, '2024-01-01 12:00:00');
            $client->request('GET', $url.$historicalId);
            self::assertResponseStatusCodeSame(404);
            $database->insert('community_publication', [
                'author_id' => $id, 'type' => 'achievement', 'source_key' => $historicalId, 'state' => 'visible',
            ]);
            $client->request('GET', '/community/publications/'.$publication($historicalId));
            self::assertResponseIsSuccessful();
            $historical = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('Succès débloqué', $historical['label']);
            self::assertSame('images/achievements/hidden.svg', $historical['illustration']);
            self::assertArrayNotHasKey('description', $historical);
        } finally {
            $database->delete('app_user', ['id' => $id]);
        }
    }

    public function testPrivacyReviewBlocksChangedCardsAndCleanupPreservesUnlocksAndWithdrawals(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $database = $manager->getConnection();
        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir().'/weight-project-review-'.bin2hex(random_bytes(6));
        $database->beginTransaction();
        try {
            $user = (new User())->setEmail('community-review-'.bin2hex(random_bytes(6)).'@example.test');
            $manager->persist($user);
            $manager->flush();
            $id = $user->getId();
            $catalog = self::getContainer()->get(AchievementCatalog::class);
            $definitions = $catalog->all();
            $publicationIds = [];
            foreach (['weights-1' => 'visible', 'weights-3' => 'withdrawn', 'ancien-succes' => 'visible'] as $key => $state) {
                $database->insert('community_publication', ['author_id' => $id, 'type' => 'achievement', 'source_key' => $key, 'state' => $state]);
                $publicationIds[$key] = $database->lastInsertId();
                self::getContainer()->get(AchievementService::class)->insertUnlock((int) $id, $key, '2024-01-01 12:00:00');
                if (!isset($definitions[$key])) {
                    continue;
                }
                $image = $definitions[$key]['illustration'];
                $filesystem->copy(dirname(__DIR__, 2).'/public/'.$image, $directory.'/public/'.$image);
                $definitions[$key]['description'] = 'Objectif de 70 kg';
            }
            $filesystem->dumpFile($directory.'/resources/achievements/catalog.json', json_encode(array_values($definitions), JSON_THROW_ON_ERROR));
            $filesystem->copy(dirname(__DIR__, 2).'/resources/achievements/community-reviewed.json', $directory.'/resources/achievements/community-reviewed.json');
            $source = new CommunityAchievementSource($database, new AchievementCatalog($directory), $directory);
            self::assertNull($source->card('weights-1'));
            self::assertSame('Succès débloqué', $source->card('ancien-succes')['label']);
            $reactor = (new User())->setEmail('community-review-reactor-'.bin2hex(random_bytes(6)).'@example.test');
            $manager->persist($reactor);
            $manager->flush();
            foreach (['weights-1', 'ancien-succes'] as $key) {
                $database->insert('community_reaction', ['publication_id' => $publicationIds[$key], 'user_id' => $reactor->getId(), 'type' => 'thank']);
            }
            $command = new RemoveUnsafeAchievementPublicationsCommand($database, $source);
            $output = new SymfonyStyle(new ArrayInput([]), new BufferedOutput());
            $count = static fn (): int => (int) $database->fetchOne('SELECT COUNT(*) FROM community_publication WHERE author_id = ?', [$id]);
            self::assertSame(0, $command($output));
            self::assertSame(3, $count());
            self::assertSame(0, $command($output, apply: true));
            self::assertSame(2, $count());
            self::assertSame(['ancien-succes' => 'visible', 'weights-3' => 'withdrawn'], $database->fetchAllKeyValue(
                'SELECT source_key, state FROM community_publication WHERE author_id = ? ORDER BY source_key', [$id],
            ));
            self::assertSame([(int) $publicationIds['ancien-succes']], array_map('intval', $database->fetchFirstColumn(
                'SELECT publication_id FROM community_reaction WHERE user_id = ?', [$reactor->getId()],
            )));
            self::assertSame(3, (int) $database->fetchOne('SELECT COUNT(*) FROM achievement_unlock WHERE user_id = ?', [$id]));
            self::assertSame(0, $command($output, apply: true));
            self::assertSame(2, $count());
        } finally {
            $database->rollBack();
            $filesystem->remove($directory);
        }
    }
}
