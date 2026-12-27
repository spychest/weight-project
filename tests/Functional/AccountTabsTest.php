<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Entity\UserIdentity;
use App\Entity\Profile;
use App\Kernel;
use App\Service\ReleaseHistory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AccountTabsTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testTabsAndPreferenceResponsesKeepTheirContext(): void
    {
        [$client, $manager, $userId] = $this->account();
        try {
            $crawler = $client->request('GET', '/account');
            self::assertResponseIsSuccessful();
            self::assertSame(['general', 'preferences', 'security', 'data', 'application'], $crawler->filter('[data-account-tab]')->extract(['data-account-tab']));
            self::assertSelectorExists('[data-account-panel="general"]:not([hidden])');
            self::assertSelectorNotExists('#account-delete-dialog[open]');

            $crawler = $client->request('GET', '/account?tab=preferences');
            self::assertSelectorExists('[data-account-panel="preferences"]:not([hidden])');
            $form = $crawler->filter('#appearance-settings form')->form();
            $parameters = $form->getPhpValues();
            $parameters['theme_preference']['darkModeEnabled'] = '1';
            $client->request('POST', $form->getUri(), $parameters, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            self::assertTrue(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['darkModeEnabled']);
            self::assertSame(1, (int) $manager->getConnection()->fetchOne(
                "SELECT COUNT(*) FROM achievement_unlock WHERE user_id = ? AND achievement_id = 'dark-mode'", [$userId],
            ));

            $parameters['theme_preference']['_token'] = 'invalid';
            unset($parameters['theme_preference']['darkModeEnabled']);
            $client->request('POST', $form->getUri(), $parameters, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(422);
            $crawler = $client->request('GET', '/account?tab=preferences');
            self::assertSelectorExists('html.dark-mode');
            self::assertSelectorExists('#theme_preference_darkModeEnabled[checked]');
            $mode = $crawler->filter('#achievement-settings form')->form(['mode' => 'hidden']);
            $client->request('POST', $mode->getUri(), $mode->getPhpValues(), server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            self::assertSame('hidden', json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['mode']);
            $crawler = $client->request('GET', '/account?tab=preferences');
            self::assertSelectorExists('[data-achievement-navigation][hidden]');
            $client->submit($crawler->filter('#discovery-settings form')->form());
            self::assertResponseRedirects('/account?tab=preferences#discovery-settings');
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $userId]);
        }
    }

    public function testApplicationTabShowsVersionAndSupportsDirectNavigation(): void
    {
        [$client, $manager, $userId] = $this->account();
        try {
            $crawler = $client->request('GET', '/account');
            self::assertSelectorNotExists('#account-panel-general #about-weight-project');
            self::assertSelectorExists('#account-panel-general > #danger-zone:last-child');
            self::assertSelectorExists('#account-panel-application[hidden]');
            $applicationTab = $crawler->filter('#account-tab-application');
            self::assertSame('/account?tab=application', $applicationTab->attr('href'));

            $client->click($applicationTab->link());
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('#account-tab-application[aria-current="page"]');
            self::assertSelectorExists('#account-panel-application:not([hidden])');
            self::assertSelectorExists('#account-panel-general[hidden]');
            self::assertSelectorTextSame('#account-panel-application #about-weight-project strong', self::getContainer()->get(ReleaseHistory::class)->currentVersion());

            $crawler = $client->reload();
            self::assertSelectorExists('#account-tab-application[aria-current="page"]');
            self::assertSelectorExists('#account-panel-application:not([hidden])');
            self::assertCount(1, $crawler->filter('#about-weight-project'));
            self::assertSelectorExists('#account-panel-application a[href="/versions"]');
            $crawler = $client->click($crawler->filter('#about-weight-project a')->link());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', 'Historique des versions');
            self::assertSelectorExists('a[href="/account?tab=application#about-weight-project"]');
            $client->click($crawler->selectLink('Retour à mon compte')->link());
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('#account-panel-application:not([hidden])');
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $userId]);
        }
    }

    public function testGoogleAccountSecurityAndDeletionConfirmation(): void
    {
        [$client, $manager, $userId] = $this->account();
        try {
            $crawler = $client->request('GET', '/account?tab=security');
            self::assertSelectorExists('[data-account-panel="security"]:not([hidden])');
            self::assertSelectorTextContains('#password-settings h2', 'Créer un mot de passe');
            self::assertSelectorNotExists('#change_password_currentPassword');
            $email = 'updated-'.bin2hex(random_bytes(6)).'@example.test';
            $client->submit($crawler->filter('#email-settings form')->form(['change_email[newEmail]' => $email]));
            self::assertResponseRedirects('/account?tab=security');
            $crawler = $client->followRedirect();
            $password = 'Un mot de passe de test 42';
            $client->submit($crawler->filter('#password-settings form')->form([
                'change_password[newPassword][first]' => $password,
                'change_password[newPassword][second]' => $password,
            ]));
            self::assertResponseRedirects('/account?tab=security');
            $client->followRedirect();
            self::assertSelectorExists('#change_password_currentPassword');

            $crawler = $client->request('GET', '/account?delete=1');
            self::assertSelectorExists('#account-delete-dialog[open]');
            $cancelUrl = $crawler->filter('[data-inline-form-dialog-close]')->attr('href');
            $client->request('GET', $cancelUrl);
            self::assertSelectorNotExists('#account-delete-dialog[open]');

            $crawler = $client->request('GET', '/account?delete=1');
            $invalidDeletion = $crawler->filter('#account-delete-dialog form')->form([
                'delete_account[currentPassword]' => 'Incorrect',
                'delete_account[confirmDeletion]' => '1',
            ]);
            $client->submit($invalidDeletion);
            self::assertSelectorExists('#account-delete-dialog[open]');
            self::assertSelectorTextContains('#account-delete-dialog', 'Le mot de passe actuel est incorrect.');
            self::assertSame($email, $manager->getConnection()->fetchOne('SELECT email FROM app_user WHERE id = ?', [$userId]));
            $crawler = $client->request('GET', '/account?delete=1');
            $client->submit($crawler->filter('#account-delete-dialog form')->form([
                'delete_account[currentPassword]' => $password,
                'delete_account[confirmDeletion]' => '1',
            ]));
            self::assertResponseRedirects('/');
            self::assertFalse($manager->getConnection()->fetchOne('SELECT email FROM app_user WHERE id = ?', [$userId]));
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $userId]);
        }
    }

    public function testReminderPreferencesValidateAndPersistWithAnAuthorizedSubscription(): void
    {
        [$client, $manager, $userId] = $this->account();
        $container = self::getContainer();
        $container->set(\App\Service\Notification\WebPushNotificationSender::class,
            new \App\Service\Notification\WebPushNotificationSender($manager, 'mailto:test@example.test', 'fixture-public', 'fixture-private'));
        try {
            $crawler = $client->request('GET', '/account?tab=preferences');
            $form = $crawler->filter('#notification-settings form')->form([
                'notification_preference[notificationsEnabled]' => '1',
                'notification_preference[notificationFrequency]' => 'daily',
            ]);
            $parameters = $form->getPhpValues();
            $client->request('POST', $form->getUri(), $parameters, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(422);
            $token = $crawler->filter('#notification-settings')->attr('data-csrf-token');
            $client->jsonRequest('POST', '/account/push-subscription', [
                'csrfToken' => $token, 'endpoint' => 'https://push.example.test/'.bin2hex(random_bytes(6)),
                'keys' => ['p256dh' => 'fixture', 'auth' => 'fixture'],
            ]);
            self::assertResponseIsSuccessful();
            $client->request('POST', $form->getUri(), $parameters, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            self::assertSame('daily', json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['notificationFrequency']);
            self::assertSame(1, (int) $manager->getConnection()->fetchOne(
                "SELECT COUNT(*) FROM achievement_unlock WHERE user_id = ? AND achievement_id = 'reminders'", [$userId],
            ));

            unset($parameters['notification_preference']['notificationsEnabled']);
            $client->request('POST', $form->getUri(), $parameters, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM push_subscription WHERE user_id = ?', [$userId]));
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $userId]);
        }
    }

    public function testDataTabExportsAndRestoresTheExistingBackupFormat(): void
    {
        [$client, $manager, $userId] = $this->account();
        $profile = (new Profile())->setUser($manager->find(User::class, $userId))->setHeight(172)
            ->setBirthDate(new \DateTimeImmutable('1990-01-01'))->setBiologicalGender('male')
            ->setDisplayName('Compte de test')->setStartingWeight(80)->setTargetWeight(75);
        $manager->persist($profile);
        $manager->flush();
        $connection = $manager->getConnection();
        $backupPath = tempnam(sys_get_temp_dir(), 'weight-account-test-');
        self::assertIsString($backupPath);

        try {
            $crawler = $client->request('GET', '/account?tab=data');
            self::assertSelectorExists('[data-account-panel="data"]:not([hidden])');
            $client->click($crawler->filter('#profile-data a[data-achievement-export]')->link());
            self::assertResponseIsSuccessful();
            $backup = $client->getResponse()->getContent();
            $document = json_decode($backup, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(1, $document['version']);
            self::assertArrayHasKey('achievements', $document);
            self::assertArrayHasKey('discoveryGuide', $document);

            $crawler = $client->request('GET', '/account?tab=data');
            $form = $crawler->filter('#restore-data form')->form();
            file_put_contents($backupPath, $backup);
            $file = new \Symfony\Component\HttpFoundation\File\UploadedFile($backupPath, 'backup.json', 'application/json', null, true);
            $parameters = $form->getPhpValues();
            $client->request('POST', $form->getUri(), $parameters, ['import_profile_data' => ['backupFile' => $file]]);
            self::assertSelectorExists('[data-account-panel="data"]:not([hidden])');
            self::assertSelectorTextContains('#restore-data', 'Tu dois confirmer le remplacement');
            $parameters['import_profile_data']['confirmReplacement'] = '1';
            $client->request('POST', $form->getUri(), $parameters, ['import_profile_data' => ['backupFile' => $file]]);
            self::assertResponseRedirects('/account?tab=data');
        } finally {
            unlink($backupPath);
            $connection->delete('app_user', ['id' => $userId]);
        }
    }

    /** @return array{KernelBrowser, EntityManagerInterface, int} */
    private function account(): array
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_achievements_v1') {
            self::markTestSkipped('Ce test nécessite la base MariaDB dédiée.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $identifier = bin2hex(random_bytes(6));
        $user = (new User())->setEmail('account-'.$identifier.'@example.test');
        $user->addIdentity(new UserIdentity('google', $identifier, $user->getEmail(), null));
        $manager->persist($user);
        $manager->flush();
        $client->loginUser($user);

        return [$client, $manager, (int) $user->getId()];
    }
}
