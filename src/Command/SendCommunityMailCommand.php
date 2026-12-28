<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Community\CommunityNotifications;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

#[AsCommand(name: 'project:community:mail:send', description: 'Envoie les e-mails communautaires enregistrés après validation des transactions.')]
final class SendCommunityMailCommand extends Command
{
    public function __construct(
        private readonly Connection $database,
        #[Autowire(service: 'mailer.default_transport')] private readonly TransportInterface $transport,
        #[Autowire('%env(COMMUNITY_MAIL_FROM)%')] private readonly string $sender,
        #[Autowire('%env(MAILER_DSN)%')] private readonly string $dsn,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!filter_var($this->sender, FILTER_VALIDATE_EMAIL) || $this->dsn === '' || str_starts_with($this->dsn, 'null://')) {
            $output->writeln('Configure MAILER_DSN et COMMUNITY_MAIL_FROM pour envoyer les e-mails communautaires.');

            return Command::FAILURE;
        }

        $now = new \DateTimeImmutable();
        $date = $now->format('Y-m-d H:i:s');
        $ids = $this->database->fetchFirstColumn(
            'SELECT id FROM community_mail_outbox WHERE sent_at IS NULL AND retry_at <= ? ORDER BY retry_at, id LIMIT 50',
            [$date],
        );
        $sent = 0;
        foreach ($ids as $id) {
            $sent += $this->database->transactional(function () use ($id, $date, $now): int {
                $mail = $this->database->fetchAssociative(
                    'SELECT id, recipient_id, kind, attempts, decision_id FROM community_mail_outbox
                    WHERE id = ? AND sent_at IS NULL AND retry_at <= ? FOR UPDATE SKIP LOCKED',
                    [$id, $date],
                );
                if ($mail === false) {
                    return 0;
                }
                $recipient = $this->database->fetchAssociative('SELECT email, roles, suspended_at FROM app_user WHERE id = ?', [$mail['recipient_id']]);
                if ($recipient === false || ($mail['kind'] === 'report_opened'
                    && ($recipient['suspended_at'] !== null || !in_array('ROLE_ADMIN', json_decode($recipient['roles'], true, flags: JSON_THROW_ON_ERROR), true)))) {
                    $this->database->delete('community_mail_outbox', ['id' => $id]);

                    return 0;
                }
                $action = $mail['decision_id'] === null ? false : $this->database->fetchOne(
                    'SELECT action FROM community_moderation_decision WHERE id = ?', [$mail['decision_id']],
                );
                $email = (new Email())->from($this->sender)->to($recipient['email'])
                    ->subject($mail['kind'] === 'report_opened' ? 'Weight Project · Nouveau dossier de modération' : 'Weight Project · Décision communautaire')
                    ->text(CommunityNotifications::message($mail['kind'], $action === false ? null : $action)
                        .($mail['kind'] === 'report_opened' ? '' : "\n\nRetrouve cette décision dans la rubrique Notifications de Weight Project."));
                $email->getHeaders()->addIdHeader('Message-ID', 'weight-community-'.$id.'@'.substr(strrchr($this->sender, '@') ?: '', 1));
                try {
                    $this->transport->send($email);
                } catch (TransportExceptionInterface) {
                    $attempts = (int) $mail['attempts'] + 1;
                    $nextAttempt = $now->modify(sprintf('+%d minutes', min(1440, 5 * 2 ** min($attempts - 1, 9))));
                    $this->database->update('community_mail_outbox', [
                        'attempts' => $attempts, 'retry_at' => $nextAttempt->format('Y-m-d H:i:s'),
                    ], ['id' => $id]);
                    $this->logger->warning('Échec d’un envoi communautaire. Une nouvelle tentative est planifiée.', ['outbox_id' => $id, 'attempts' => $attempts]);

                    return 0;
                }
                $this->database->update('community_mail_outbox', ['sent_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')], ['id' => $id]);

                return 1;
            });
        }
        $output->writeln(sprintf('%d e-mail(s) envoyé(s).', $sent));

        return Command::SUCCESS;
    }
}
