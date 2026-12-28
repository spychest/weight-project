<?php

declare(strict_types=1);

namespace App\Controller;

use App\Community\CommunityModerationAction;
use App\Community\CommunityReportReason;
use App\Entity\User;
use App\Repository\CommunityPublicationRepository;
use App\Repository\UserRepository;
use App\Service\Community\CommunityAvatarProvider;
use App\Service\Community\CommunityModeration;
use App\Service\Community\CommunityPublicationProjection;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/community')]
#[IsGranted('ROLE_ADMIN')]
final class AdminCommunityController extends AbstractController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    #[Route('', name: 'app_admin_community', methods: ['GET'])]
    public function index(Connection $database, Request $request): Response
    {
        $closed = $request->query->getBoolean('closed');
        $before = max(0, $request->query->getInt('before'));
        $cases = $database->fetchAllAssociative(
            'SELECT c.id, c.target_type, c.opened_at, c.resolved_at, p.display_name,
                (SELECT COUNT(*) FROM community_report r WHERE r.case_id = c.id) AS report_count
            FROM community_moderation_case c LEFT JOIN profile p ON p.user_id = c.member_id
            WHERE c.resolved_at IS '.($closed ? 'NOT NULL' : 'NULL')
            .($before > 0 ? ' AND c.id < :before' : '').' ORDER BY c.id DESC LIMIT 26',
            $before > 0 ? ['before' => $before] : [],
        );
        $next = count($cases) > 25 ? $cases[24]['id'] : null;

        return $this->render('admin/community.html.twig', [
            'cases' => array_slice($cases, 0, 25), 'closed' => $closed, 'next' => $next,
        ], new Response(headers: self::HEADERS));
    }

    #[Route('/{id}', name: 'app_admin_community_case', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'POST'])]
    public function review(
        int $id,
        Request $request,
        Connection $database,
        CommunityModeration $moderation,
        CommunityPublicationRepository $publications,
        CommunityPublicationProjection $projection,
    ): Response {
        $case = $database->fetchAssociative(
            'SELECT c.id, c.member_id, c.target_type, c.target_id, c.opened_at, c.resolved_at,
                p.display_name, p.avatar_filename, p.google_avatar_url, u.community_suspension_permanent, u.community_suspended_until
            FROM community_moderation_case c JOIN app_user u ON u.id = c.member_id
            LEFT JOIN profile p ON p.user_id = c.member_id WHERE c.id = ?',
            [$id],
        );
        if ($case === false) {
            throw $this->createNotFoundException();
        }
        $publication = $case['target_type'] === 'publication' ? $publications->find((int) $case['target_id']) : null;
        $suspended = (bool) $case['community_suspension_permanent'] || ($case['community_suspended_until'] !== null
            && new \DateTimeImmutable($case['community_suspended_until']) > new \DateTimeImmutable());
        $actions = $case['resolved_at'] === null ? [
            CommunityModerationAction::Dismiss, CommunityModerationAction::ResetAvatar, CommunityModerationAction::RequireName,
        ] : [];
        if (!$suspended && $case['resolved_at'] === null) {
            $actions[] = CommunityModerationAction::SuspendTemporary;
            $actions[] = CommunityModerationAction::SuspendPermanent;
        }
        if ($case['resolved_at'] === null && $publication !== null && !$publication->getState()->preservesUniqueness()) {
            $actions[] = CommunityModerationAction::Withdraw;
        }
        if ($suspended) {
            $actions[] = CommunityModerationAction::LiftSuspension;
        }
        $error = null;
        if ($request->isMethod('POST')) {
            $administrator = $this->getUser();
            if (!$administrator instanceof User || !$this->isCsrfTokenValid('community-moderate-'.$id, $request->request->getString('_token'))) {
                return new Response(status: 403, headers: self::HEADERS);
            }
            $action = CommunityModerationAction::tryFrom($request->request->getString('decision'));
            if (!in_array($action, $actions, true) || $request->request->getString('confirmed') !== '1') {
                $error = 'Choisis une décision disponible et confirme son application.';
            } else {
                $until = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->request->getString('until'));
                if ($action === CommunityModerationAction::SuspendTemporary
                    && ($until === false || $until->format('Y-m-d') !== $request->request->getString('until'))) {
                    $error = 'Indique une date de fin valide.';
                } else {
                    try {
                        $moderation->decide($administrator, $id, $action, $until === false ? null : $until);

                        return $this->redirectToRoute('app_admin_community_case', ['id' => $id], 303);
                    } catch (\DomainException $exception) {
                        $error = $exception->getMessage();
                    }
                }
            }
        }
        $reportsAfter = max(0, $request->query->getInt('reportsAfter'));
        $historyBefore = max(0, $request->query->getInt('historyBefore'));
        $reports = $database->fetchAllAssociative(
            'SELECT id, reason, filed_at FROM community_report WHERE case_id = ? AND id > ? ORDER BY id LIMIT 26',
            [$id, $reportsAfter],
        );
        $history = $database->fetchAllAssociative(
            'SELECT id, action, decided_at, ends_at, ended_at FROM community_moderation_decision WHERE member_id = ?'
            .($historyBefore > 0 ? ' AND id < ?' : '').' ORDER BY id DESC LIMIT 26',
            $historyBefore > 0 ? [$case['member_id'], $historyBefore] : [$case['member_id']],
        );

        return $this->render('admin/community_case.html.twig', [
            'case' => ['id' => $id, 'name' => $case['display_name'], 'type' => $case['target_type'], 'resolvedAt' => $case['resolved_at']],
            'avatar' => $case['target_type'] === 'profile' && ($case['avatar_filename'] !== null || $case['google_avatar_url'] !== null),
            'publication' => $publication === null || $publication->getState()->preservesUniqueness() ? null : ($projection->forPublications([$publication])[$publication->getId()] ?? null),
            'reports' => array_map(static fn (array $report): array => [
                'label' => CommunityReportReason::from($report['reason'])->label(), 'date' => $report['filed_at'],
            ], array_slice($reports, 0, 25)),
            'reportCount' => (int) $database->fetchOne('SELECT COUNT(*) FROM community_report WHERE case_id = ?', [$id]),
            'reportsAfter' => $reportsAfter,
            'nextReports' => count($reports) > 25 ? $reports[24]['id'] : null,
            'history' => array_map(static fn (array $decision): array => [
                'label' => CommunityModerationAction::from($decision['action'])->label(), 'date' => $decision['decided_at'],
                'until' => $decision['ends_at'], 'endedAt' => $decision['ended_at'],
            ], array_slice($history, 0, 25)),
            'historyBefore' => $historyBefore,
            'nextHistory' => count($history) > 25 ? $history[24]['id'] : null,
            'actions' => $actions, 'error' => $error,
        ], new Response(status: $error === null ? 200 : 422, headers: self::HEADERS));
    }

    #[Route('/{id}/avatar', name: 'app_admin_community_avatar', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function avatar(int $id, Connection $database, UserRepository $users, CommunityAvatarProvider $avatars): Response
    {
        $memberId = $database->fetchOne("SELECT member_id FROM community_moderation_case WHERE id = ? AND target_type = 'profile'", [$id]);
        $profile = $memberId === false ? null : $users->find((int) $memberId)?->getProfile();
        $image = $profile === null ? null : $avatars->load($profile);
        if ($image === null) {
            return new Response(status: 404, headers: self::HEADERS);
        }

        return new Response($image['content'], headers: self::HEADERS + ['Content-Type' => $image['mime'], 'X-Content-Type-Options' => 'nosniff']);
    }
}
