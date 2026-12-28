<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Community\CommunityPreference;
use App\Community\CommunityPublicationOrigin;
use App\Community\CommunityPublicationState;
use App\Community\CommunityPublicationType;
use App\Community\CommunityReactionType;
use App\Entity\User;
use App\Entity\CommunityPublication;
use App\Repository\CommunityPublicationRepository;
use App\Repository\CommunityReactionRepository;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityPublicationService;
use App\Service\Community\CommunityPublicationProjection;
use App\Tests\Fixture\CommunityTestSource;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CommunityFoundationsTest extends KernelTestCase
{
    private EntityManagerInterface $manager;
    private Connection $connection;
    private CommunityPublicationService $service;
    private CommunityAccessPolicy $accessPolicy;
    private CommunityPublicationProjection $projection;
    /** @var array<string, CommunityTestSource> */
    private array $sources;
    private User $author;
    private User $reader;

    protected function setUp(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }

        self::bootKernel();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->accessPolicy = self::getContainer()->get(CommunityAccessPolicy::class);
        $this->sources = [];
        foreach (CommunityPublicationType::cases() as $type) {
            $this->sources[$type->value] = new CommunityTestSource($type);
        }
        $this->projection = new CommunityPublicationProjection($this->sources);
        $this->service = new CommunityPublicationService(
            $this->manager,
            self::getContainer()->get(CommunityPublicationRepository::class),
            self::getContainer()->get(CommunityReactionRepository::class),
            $this->accessPolicy,
            $this->projection,
            self::getContainer()->get(\App\Service\Community\CommunityNotificationWriter::class),
        );
        $this->connection = $this->manager->getConnection();
        $this->connection->beginTransaction();
        $this->author = $this->createUser();
        $this->reader = $this->createUser();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function testWithdrawalKeepsOnlyTheUniquenessRecordAndInvalidationIsReversible(): void
    {
        $publication = $this->share($this->author, CommunityPublicationType::Recipe, '123');
        self::assertNotNull($publication);
        self::assertSame($publication, $this->service->confirmManual($this->author, CommunityPublicationType::Recipe, '123', true));
        $this->service->setReaction($this->reader, $publication, CommunityReactionType::Thank, true);

        $publishedAt = $publication->getPublishedAt()?->getTimestamp();
        $this->service->setTemporarilyHidden($publication, true);
        self::assertSame(CommunityPublicationState::Hidden, $publication->getState());
        self::assertFalse($this->accessPolicy->canRead($this->reader, $publication));
        self::assertSame(1, $this->countRows('community_reaction', 'publication_id', $publication->getId()));
        $this->service->setTemporarilyHidden($publication, false);
        self::assertSame($publishedAt, $publication->getPublishedAt()?->getTimestamp());
        self::assertSame(CommunityPublicationState::Visible, $publication->getState());

        $publicationId = $publication->getId();
        $this->service->invalidate($publication);
        $this->service->invalidate($publication);
        self::assertSame(0, $this->countRows('community_publication', 'id', $publicationId));
        self::assertSame(0, $this->countRows('community_reaction', 'publication_id', $publicationId));
        self::assertSame('share', $this->service->preview($this->author, CommunityPublicationType::Recipe, '123')['state']);
        $publication = $this->share($this->author, CommunityPublicationType::Recipe, '123');
        self::assertNotNull($publication);
        self::assertNotSame($publicationId, $publication->getId());

        try {
            $this->service->withdraw($this->reader, $publication, true);
            self::fail('Seul l’auteur peut retirer la publication.');
        } catch (AccessDeniedException) {
            self::assertSame(CommunityPublicationState::Visible, $publication->getState());
        }

        $this->service->withdraw($this->author, $publication, true);
        $this->service->invalidate($publication);
        self::assertNull($this->service->confirmManual($this->author, CommunityPublicationType::Recipe, '123', true));
        self::assertSame('already_shared', $this->service->preview($this->author, CommunityPublicationType::Recipe, '123')['state']);
        self::assertSame(CommunityPublicationState::Withdrawn, $publication->getState());
        self::assertNull($publication->getPublishedAt());
        self::assertSame(0, $this->countRows('community_reaction', 'publication_id', $publication->getId()));
        self::assertSame(1, $this->countRows('community_publication', 'author_id', $this->author->getId()));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->connection->insert('community_publication', [
            'author_id' => $this->author->getId(), 'type' => 'recipe', 'source_key' => '123', 'state' => 'visible',
        ]);
    }

    public function testReactionsAreIdempotentAndAccountsAreDeletedInCascade(): void
    {
        $publication = $this->share($this->author, CommunityPublicationType::Milestone, '123');
        $withdrawn = $this->share($this->author, CommunityPublicationType::FinalGoal, '12443fe9-47a2-4c64-b630-5541afc5a190');
        self::assertNotNull($publication);
        self::assertNotNull($withdrawn);
        $this->service->withdraw($this->author, $withdrawn, true);
        $thirdUser = $this->createUser();

        try {
            $this->service->setReaction($this->author, $publication, CommunityReactionType::Encourage, true);
            self::fail('L’auteur ne peut pas réagir.');
        } catch (AccessDeniedException) {
            self::assertSame(0, $this->countRows('community_reaction', 'publication_id', $publication->getId()));
        }

        foreach (CommunityReactionType::cases() as $type) {
            $this->service->setReaction($this->reader, $publication, $type, true);
            $this->service->setReaction($this->reader, $publication, $type, true);
        }
        self::assertSame(3, $this->countRows('community_reaction', 'user_id', $this->reader->getId()));
        $this->service->setReaction($this->reader, $publication, CommunityReactionType::Thank, false);
        $this->service->setReaction($this->reader, $publication, CommunityReactionType::Thank, false);
        self::assertSame(2, $this->countRows('community_reaction', 'user_id', $this->reader->getId()));
        $this->service->setReaction($thirdUser, $publication, CommunityReactionType::Thank, true);

        try {
            $this->connection->insert('community_reaction', [
                'publication_id' => $publication->getId(), 'user_id' => $thirdUser->getId(), 'type' => 'thank',
            ]);
            self::fail('La contrainte SQL doit interdire une réaction identique.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(3, $this->countRows('community_reaction', 'publication_id', $publication->getId()));
        }

        $this->connection->delete('app_user', ['id' => $this->reader->getId()]);
        self::assertSame(1, $this->countRows('community_reaction', 'publication_id', $publication->getId()));
        $this->connection->delete('app_user', ['id' => $this->author->getId()]);
        self::assertSame(0, $this->countRows('community_publication', 'author_id', $this->author->getId()));
        self::assertSame(0, $this->countRows('community_reaction', 'publication_id', $publication->getId()));
    }

    public function testFeedUsesTwentyVisiblePublicationsAndAStableCursor(): void
    {
        $repository = self::getContainer()->get(CommunityPublicationRepository::class);
        $suspendedAuthor = $this->createUser();
        $hiddenPublication = $this->share($suspendedAuthor, CommunityPublicationType::Achievement, 'recipes-1');
        self::assertNotNull($hiddenPublication);
        $suspendedAuthor->suspend();
        $this->manager->flush();

        for ($sourceId = 1; $sourceId <= 23; ++$sourceId) {
            $this->share($this->author, CommunityPublicationType::Recipe, (string) $sourceId);
        }

        $batch = $repository->findVisibleBatch($this->reader);
        self::assertCount(20, $batch['publications']);
        self::assertSame('23', $batch['publications'][0]->getSourceKey());
        self::assertSame($batch['publications'][19]->getId(), $batch['nextCursor']);
        $remaining = $repository->findVisibleBatch($this->reader, $batch['nextCursor']);
        self::assertSame(['3', '2', '1'], array_map(static fn ($publication) => $publication->getSourceKey(), $remaining['publications']));
        self::assertNull($remaining['nextCursor']);
        self::assertSame([], $repository->findVisibleBatch($suspendedAuthor)['publications']);

        $this->expectException(AccessDeniedException::class);
        $this->service->setReaction($this->reader, $hiddenPublication, CommunityReactionType::Thank, true);
    }

    public function testDatabaseRejectsAnUnknownAuthor(): void
    {
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->connection->insert('community_publication', [
            'author_id' => -1, 'type' => 'recipe', 'source_key' => '1', 'state' => 'visible',
        ]);
    }

    public function testAutomaticPublicationUsesLiveEventsPreferencesAndTheOuterTransaction(): void
    {
        $type = CommunityPublicationType::Milestone;
        $this->sources[$type->value]->owners['100'] = [(int) $this->author->getId()];
        self::assertNull($this->service->publishAutomatically($this->author, $type, '100', CommunityPublicationOrigin::LiveEvent));
        $this->author->getCommunityPreferences()->set(CommunityPreference::AutoShareMilestones, true);
        $this->author->getCommunityPreferences()->set(CommunityPreference::AutoShareAchievements, true);
        $this->author->setAchievementMode('hidden');
        $this->manager->flush();
        foreach (CommunityPublicationOrigin::cases() as $origin) {
            if ($origin !== CommunityPublicationOrigin::LiveEvent) {
                self::assertNull($this->service->publishAutomatically($this->author, $type, '100', $origin));
            }
        }
        $this->sources['recipe']->owners['100'] = [(int) $this->author->getId()];
        $this->sources['achievement']->owners['recipes-1'] = [(int) $this->author->getId()];
        self::assertNull($this->service->publishAutomatically($this->author, CommunityPublicationType::Recipe, '100', CommunityPublicationOrigin::LiveEvent));
        self::assertNull($this->service->publishAutomatically($this->author, CommunityPublicationType::Achievement, 'recipes-1', CommunityPublicationOrigin::LiveEvent));

        $this->connection->beginTransaction();
        try {
            $publication = $this->service->publishAutomatically($this->author, $type, '100', CommunityPublicationOrigin::LiveEvent);
            self::assertNotNull($publication);
            self::assertSame($publication, $this->service->publishAutomatically($this->author, $type, '100', CommunityPublicationOrigin::LiveEvent));
            self::assertSame(1, $this->countRows('community_publication', 'author_id', $this->author->getId()));
        } finally {
            $this->connection->rollBack();
        }
        self::assertSame(0, $this->countRows('community_publication', 'author_id', $this->author->getId()));
    }

    public function testDisabledAccountsDisappearFromTheFeedAndReactionCountsWithoutLosingContributions(): void
    {
        $publications = self::getContainer()->get(CommunityPublicationRepository::class);
        $reactions = self::getContainer()->get(CommunityReactionRepository::class);
        $publication = $this->share($this->author, CommunityPublicationType::Recipe, '42');
        self::assertNotNull($publication);
        $publicationId = $publication->getId();
        self::assertNotNull($publicationId);
        $publishedAt = $publication->getPublishedAt();
        $this->service->setReaction($this->reader, $publication, CommunityReactionType::Thank, true);
        self::assertSame([$publicationId => ['thank' => 1]], $reactions->countVisibleByType($this->author, [$publicationId]));

        $this->reader->getCommunityPreferences()->set(CommunityPreference::Enabled, false);
        $this->manager->flush();
        self::assertSame([], $reactions->countVisibleByType($this->author, [$publicationId]));
        self::assertSame([], $publications->findVisibleBatch($this->reader)['publications']);
        self::assertFalse($this->accessPolicy->canViewProfile($this->author, $this->reader));
        self::assertFalse($this->accessPolicy->canReact($this->reader, $publication));
        try {
            $this->share($this->reader, CommunityPublicationType::Recipe, '43');
            self::fail('Un compte désactivé ne peut pas publier.');
        } catch (AccessDeniedException) {
            self::assertSame(0, $this->countRows('community_publication', 'author_id', $this->reader->getId()));
        }

        $this->reader->getCommunityPreferences()->set(CommunityPreference::Enabled, true);
        $this->author->getCommunityPreferences()->set(CommunityPreference::Enabled, false);
        $this->manager->flush();
        self::assertSame([], $publications->findVisibleBatch($this->reader)['publications']);
        self::assertSame([], $reactions->countVisibleByType($this->reader, [$publicationId]));
        self::assertFalse($this->accessPolicy->canRead($this->reader, $publication));

        $this->author->getCommunityPreferences()->set(CommunityPreference::Enabled, true);
        $this->manager->flush();
        self::assertSame([$publication], $publications->findVisibleBatch($this->reader)['publications']);
        self::assertSame([$publicationId => ['thank' => 1]], $reactions->countVisibleByType($this->reader, [$publicationId]));
        self::assertSame($publishedAt?->getTimestamp(), $publication->getPublishedAt()?->getTimestamp());
        $this->service->invalidate($publication);
        self::assertSame([], $reactions->countVisibleByType($this->reader, [$publicationId]));
    }

    #[DataProvider('missingReferences')]
    public function testDatabaseRejectsAnUnknownReactionReference(bool $publicationMissing): void
    {
        $publication = $this->share($this->author, CommunityPublicationType::Recipe, '1');
        self::assertNotNull($publication);
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->connection->insert('community_reaction', [
            'publication_id' => $publicationMissing ? -1 : $publication->getId(),
            'user_id' => $publicationMissing ? $this->reader->getId() : -1,
            'type' => 'thank',
        ]);
    }

    /** @return iterable<string, array{bool}> */
    public static function missingReferences(): iterable
    {
        yield 'publication' => [true];
        yield 'membre' => [false];
    }

    private function createUser(): User
    {
        $user = (new User())->setEmail('community-'.bin2hex(random_bytes(6)).'@example.test');
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function share(User $author, CommunityPublicationType $type, string $key): ?CommunityPublication
    {
        $this->sources[$type->value]->owners[$key] = [(int) $author->getId()];

        return $this->service->confirmManual($author, $type, $key, true);
    }

    private function countRows(string $table, string $column, ?int $value): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM $table WHERE $column = ?", [$value]);
    }
}
