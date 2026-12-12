<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Entity\Profile;
use App\Kernel;
use App\Service\Achievement\AchievementService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\Process;

final class AchievementPageTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testPageFiltersAccessModesAndUnauthorizedBrowserActions(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_achievements_v1') {
            self::markTestSkipped('Ce test nécessite la base MariaDB dédiée au lot succès.');
        }

        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $service = $container->get(AchievementService::class);
        $user = (new User())->setEmail('achievement-page-'.bin2hex(random_bytes(6)).'@example.test')->setRoles(['ROLE_ADMIN']);
        $manager->persist($user);
        $service->save($user, ['registered']);
        $userId = $user->getId();
        $client->loginUser($user);

        try {
            $client->request('GET', '/mes-succes');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('#achievement-total', '1/52');
            self::assertSelectorCount(52, '.achievement-card');
            self::assertSelectorCount(51, '.achievement-card-locked');
            $client->request('GET', '/mes-succes?etat=unlocked');
            self::assertSelectorCount(1, '.achievement-card');
            self::assertSelectorTextContains('.achievement-card h3', 'On commence déjà ?');
            $client->request('GET', '/mes-succes?etat=locked');
            self::assertSelectorCount(51, '.achievement-card');
            self::assertSelectorTextNotContains('.achievements-page', "Discor'Dishes");
            $client->request('POST', '/account/achievements/event', ['event' => 'goal-reached']);
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', '/account/achievements/event', ['event' => 'pwa-installed']);
            self::assertResponseStatusCodeSame(403);

            $crawler = $client->request('GET', '/mes-succes');
            $token = $crawler->filter('[data-pwa-token]')->attr('data-pwa-token');
            $client->request('POST', '/account/achievements/event', ['event' => 'pwa-installed', '_token' => $token]);
            self::assertResponseStatusCodeSame(204);

            $account = $manager->find(User::class, $userId);
            self::assertInstanceOf(User::class, $account);
            $service->changeMode($account, 'silent');
            $client->request('GET', '/mes-succes');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('[data-toast-url]');

            $account = $manager->find(User::class, $userId);
            self::assertInstanceOf(User::class, $account);
            $service->changeMode($account, 'hidden');
            $client->request('GET', '/mes-succes');
            self::assertResponseStatusCodeSame(404);
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $userId]);
        }
    }

    public function testReplayingAValidWeightFormDoesNotCreateAnotherEntry(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_achievements_v1') {
            self::markTestSkipped('Ce test nécessite la base MariaDB dédiée au lot succès.');
        }

        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $service = $container->get(AchievementService::class);
        $user = (new User())->setEmail('achievement-form-'.bin2hex(random_bytes(6)).'@example.test');
        $profile = (new Profile())->setUser($user)->setHeight(170)->setBirthDate(new \DateTimeImmutable('1990-01-01'))
            ->setBiologicalGender('other')->setDisplayName('Test')->setStartingWeight(90)->setTargetWeight(75);
        $manager->persist($user);
        $manager->persist($profile);
        $manager->flush();
        $userId = (int) $user->getId();
        $profileId = $profile->getId();
        $client->loginUser($user);

        try {
            $crawler = $client->request('GET', '/weight/new');
            $form = $crawler->filter('.form-card form')->form();
            $form['weight_entry[weight]'] = '80';
            $form['weight_entry[measuredAt]'] = (new \DateTimeImmutable())->format('Y-m-d\TH:i');
            $submission = $form->getPhpValues();
            $client->request('POST', '/weight/new', $submission);
            self::assertResponseRedirects('/dashboard');
            $client->request('POST', '/weight/new', $submission);
            self::assertResponseRedirects('/dashboard');
            self::assertSame(1, $service->progress($userId, 'weights'));
            self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM weight_entry WHERE profile_id = ?', [$profileId]));
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $userId]);
        }
    }

    public function testConcurrentRequestsUnlockOnlyOnce(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_achievements_v1') {
            self::markTestSkipped('Ce test nécessite la base MariaDB dédiée au lot succès.');
        }

        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail('achievement-race-'.bin2hex(random_bytes(6)).'@example.test');
        $manager->persist($user);
        $manager->flush();
        $userId = (int) $user->getId();
        $script = <<<'PHP'
            require 'tests/bootstrap.php';
            $kernel = new App\Kernel('test', true);
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            $manager = $container->get(Doctrine\ORM\EntityManagerInterface::class);
            $user = $manager->find(App\Entity\User::class, (int) $argv[1]);
            $container->get(App\Service\Achievement\AchievementService::class)->browserOrExportAction($user, 'pwa');
            PHP;
        $workers = [];
        try {
            for ($index = 0; $index < 2; ++$index) {
                $worker = new Process([PHP_BINARY, '-r', $script, (string) $userId], dirname(__DIR__, 2));
                $worker->start();
                $workers[] = $worker;
            }
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            }
            self::assertSame(1, (int) $manager->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM achievement_unlock WHERE user_id = ? AND achievement_id = ? AND pending_toast = 1',
                [$userId, 'pwa'],
            ));
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            $manager->getConnection()->delete('app_user', ['id' => $userId]);
        }
    }
}
