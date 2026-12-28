<?php

namespace App\Security;

use App\Entity\User;
use App\Entity\UserIdentity;
use App\Repository\UserIdentityRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Achievement\AchievementService;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Security\Authenticator\OAuth2Authenticator;
use League\OAuth2\Client\Provider\GoogleUser;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class GoogleAuthenticator extends OAuth2Authenticator
{
    public function __construct(
        private readonly ClientRegistry $clientRegistry,
        private readonly UserRepository $userRepository,
        private readonly UserIdentityRepository $identityRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AchievementService $achievementService,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->attributes->get('_route') === 'app_google_check';
    }

    public function authenticate(Request $request): Passport
    {
        $googleClient = $this->clientRegistry->getClient('google');
        $accessToken = $this->fetchAccessToken($googleClient);
        $rememberMeBadge = new RememberMeBadge();
        if ($request->getSession()->remove('google_remember_me') === true) {
            $rememberMeBadge->enable();
        }

        return new SelfValidatingPassport(new UserBadge(
            'google_'.$accessToken->getToken(),
            function () use ($googleClient, $accessToken, $request): User {
                $googleUser = $googleClient->fetchUserFromToken($accessToken);
                if (!$googleUser instanceof GoogleUser || $googleUser->getEmail() === null) {
                    throw new CustomUserMessageAuthenticationException(
                        'Google n’a pas fourni une adresse e-mail utilisable.',
                    );
                }

                return $this->findOrCreateUserFromGoogle($googleUser, $request);
            },
        ), [$rememberMeBadge]);
    }

    public function onAuthenticationSuccess(
        Request $request,
        TokenInterface $token,
        string $firewallName,
    ): Response {
        $user = $token->getUser();
        $routeName = $user instanceof User && $user->getProfile() === null
            ? 'app_profile_new'
            : 'app_dashboard';

        return new RedirectResponse($this->urlGenerator->generate($routeName));
    }

    public function onAuthenticationFailure(
        Request $request,
        AuthenticationException $exception,
    ): Response {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $exception->getMessageKey());
        }

        return new RedirectResponse($this->urlGenerator->generate('app_login'));
    }

    private function findOrCreateUserFromGoogle(GoogleUser $googleUser, Request $request): User
    {
        $googleUserId = (string) $googleUser->getId();
        $googleAvatarUrl = $googleUser->getAvatar();
        $userIdToLink = $request->getSession()->remove('google_identity_link_user_id');
        $identity = $this->identityRepository->findGoogleIdentity($googleUserId);

        if ($identity !== null) {
            if (is_int($userIdToLink) && $identity->getUser()->getId() !== $userIdToLink) {
                throw new CustomUserMessageAuthenticationException(
                    'Ce compte Google est déjà associé à un autre compte.',
                );
            }

            $this->synchronizeGoogleAvatar($identity, $googleAvatarUrl);

            return $identity->getUser();
        }

        if (is_int($userIdToLink)) {
            $userToLink = $this->userRepository->find($userIdToLink);
            if ($userToLink instanceof User) {
                $identity = new UserIdentity(
                    'google',
                    $googleUserId,
                    $googleUser->getEmail(),
                    $googleAvatarUrl,
                );
                $userToLink->addIdentity($identity);
                if (!$userToLink->isCommunityGoogleAvatarReset()) {
                    $userToLink->getProfile()?->setGoogleAvatarUrl($googleAvatarUrl);
                }
                $this->achievementService->save($userToLink, ['google']);

                return $userToLink;
            }
        }

        $existingUser = $this->userRepository->findOneByEmail($googleUser->getEmail());
        if ($existingUser !== null) {
            throw new CustomUserMessageAuthenticationException(
                'Un compte existe déjà avec cet e-mail. Connecte-toi avec ton mot de passe avant d’y associer Google.',
            );
        }

        $newUser = (new User())
            ->setEmail($googleUser->getEmail())
            ->setEmailVerified(true);
        $newUser->addIdentity(new UserIdentity(
            'google',
            $googleUserId,
            $googleUser->getEmail(),
            $googleAvatarUrl,
        ));
        $this->entityManager->persist($newUser);
        $this->achievementService->save($newUser, ['registered', 'google']);

        return $newUser;
    }

    private function synchronizeGoogleAvatar(UserIdentity $identity, ?string $googleAvatarUrl): void
    {
        $identity->setProviderAvatarUrl($googleAvatarUrl);
        if (!$identity->getUser()->isCommunityGoogleAvatarReset()) {
            $identity->getUser()->getProfile()?->setGoogleAvatarUrl($googleAvatarUrl);
        }
        $this->entityManager->flush();
    }
}
