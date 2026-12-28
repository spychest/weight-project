<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Profile;
use App\Entity\Recipe;
use App\Entity\User;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CommunityRecipeShareTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testOwnerCanShareHistoricAndRecentRecipesAndTheirLifecycleIsIndependent(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $author = $this->createAccount($manager, 'Auteur');
        $reader = $this->createAccount($manager, 'Lecteur');
        $oldRecipe = $this->createRecipe($manager, $author, 'Recette historique');
        $newRecipe = $this->createRecipe($manager, $author, 'Recette récente');
        $oldId = $oldRecipe->getId();
        $newId = $newRecipe->getId();
        $authorId = $author->getId();
        $readerId = $reader->getId();
        $connection->update('recipe', ['created_at' => '2024-01-01 12:00:00'], ['id' => $oldId]);

        try {
            $client->loginUser($reader);
            $client->request('GET', '/recipes/'.$oldId);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('a[href*="/community/publications/"]');
            $client->request('GET', '/community/publications/source/recipe/'.$oldId);
            self::assertResponseStatusCodeSame(404);

            $client->loginUser($author);
            $detail = $client->request('GET', '/recipes/'.$oldId);
            self::assertResponseIsSuccessful();
            $preview = $client->click($detail->selectLink('Partager')->link());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('.community-recipe-content h2', 'Recette historique');
            self::assertSelectorNotExists('.recipe-card-author');
            self::assertSelectorTextNotContains('.community-recipe-meta', 'vue');
            $previewCard = $preview->filter('.community-recipe-content')->html();
            $confirm = $preview->selectButton('Confirmer le partage')->form();
            $client->submit($confirm);
            self::assertResponseStatusCodeSame(303);
            $publicationUrl = $client->getResponse()->headers->get('Location');
            self::assertNotNull($publicationUrl);
            $published = $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSame($previewCard, $published->filter('.community-recipe-content')->html());
            self::assertSelectorExists('.community-recipe-link[href="/recipes/'.$oldId.'"]');
            $publishedDate = $published->filter('time')->attr('datetime');
            $client->submit($confirm);
            self::assertResponseRedirects($publicationUrl, 303);
            $publicationId = $connection->fetchOne('SELECT id FROM community_publication WHERE author_id = ? AND type = ? AND source_key = ?', [$authorId, 'recipe', (string) $oldId]);
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM community_publication WHERE author_id = ?', [$authorId]));

            $connection->insert('community_reaction', ['publication_id' => $publicationId, 'user_id' => $readerId, 'type' => 'thank']);
            $connection->update('recipe', ['title' => 'Recette actualisée', 'servings' => 6], ['id' => $oldId]);
            $published = $client->request('GET', $publicationUrl);
            self::assertSelectorTextSame('.community-recipe-content h2', 'Recette actualisée');
            self::assertSelectorTextContains('.community-recipe-meta', '6 portions');
            self::assertSame($publishedDate, $published->filter('time')->attr('datetime'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM community_reaction WHERE publication_id = ?', [$publicationId]));

            $connection->update('app_user', ['community_enabled' => 0], ['id' => $authorId]);
            $client->request('GET', $publicationUrl);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/recipes/'.$oldId);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('a[href*="/community/publications/"]');
            $connection->update('app_user', ['community_enabled' => 1], ['id' => $authorId]);

            $recipePage = $client->request('GET', '/recipes/'.$oldId);
            self::assertSame($publicationUrl, $recipePage->selectLink('Voir la publication')->attr('href'));
            $published = $client->request('GET', $publicationUrl);
            $client->submit($published->selectButton('Confirmer le retrait')->form());
            self::assertResponseRedirects('/recipes/'.$oldId, 303);
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM community_reaction WHERE publication_id = ?', [$publicationId]));
            $client->followRedirect();
            self::assertSelectorTextContains('.recipe-page-actions [aria-disabled="true"]', 'Déjà partagé');
            $client->submit($confirm);
            self::assertSelectorTextContains('main', 'Déjà partagé');
            $client->request('GET', '/recipes');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', 'Recette actualisée');

            $detail = $client->request('GET', '/recipes/'.$newId);
            $preview = $client->click($detail->selectLink('Partager')->link());
            $client->submit($preview->selectButton('Confirmer le partage')->form());
            self::assertResponseStatusCodeSame(303);
            $newPublicationUrl = $client->getResponse()->headers->get('Location');
            $newPublicationId = $connection->fetchOne('SELECT id FROM community_publication WHERE author_id = ? AND source_key = ?', [$authorId, (string) $newId]);
            $connection->insert('community_reaction', ['publication_id' => $newPublicationId, 'user_id' => $readerId, 'type' => 'thank']);
            $detail = $client->request('GET', '/recipes/'.$newId);
            $client->submit($detail->filter('form[action="/recipes/'.$newId.'/delete"]')->form());
            self::assertResponseRedirects('/recipes/mine');
            self::assertFalse($connection->fetchOne('SELECT id FROM community_publication WHERE id = ?', [$newPublicationId]));
            self::assertFalse($connection->fetchOne('SELECT id FROM community_reaction WHERE publication_id = ?', [$newPublicationId]));
            $client->request('GET', $newPublicationUrl);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $connection->delete('app_user', ['id' => $authorId]);
            $connection->delete('app_user', ['id' => $readerId]);
        }
    }

    private function createAccount(EntityManagerInterface $manager, string $displayName): User
    {
        $user = (new User())->setEmail('community-recipe-'.bin2hex(random_bytes(6)).'@example.test');
        $profile = (new Profile())->setUser($user)->setDisplayName($displayName)->setHeight(173)->setBiologicalGender('female')
            ->setBirthDate(new \DateTimeImmutable('2000-01-03'))->setStartingWeight(80)->setTargetWeight(75);
        $manager->persist($user);
        $manager->persist($profile);
        $manager->flush();

        return $user;
    }

    private function createRecipe(EntityManagerInterface $manager, User $owner, string $title): Recipe
    {
        $recipe = (new Recipe())->setProfile($owner->getProfile())->setTitle($title)->setServings(4)->setVegetarian(true)
            ->setIngredients([['name' => 'Tomate', 'quantity' => 2, 'unit' => 'pièce']])->setPreparationSteps(['Mélanger.']);
        $manager->persist($recipe);
        $manager->flush();

        return $recipe;
    }
}
