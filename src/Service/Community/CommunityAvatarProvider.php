<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Entity\Profile;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class CommunityAvatarProvider
{
    private const MAX_SIZE = 5 * 1024 * 1024;
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private string $projectDirectory,
        private HttpClientInterface $httpClient,
    ) {
    }

    public function hasAvatar(Profile $profile): bool
    {
        return $this->localPath($profile) !== null || $this->googleUrl($profile) !== null;
    }

    /** @return array{content: string, mime: string}|null */
    public function load(Profile $profile): ?array
    {
        $localPath = $this->localPath($profile);
        $url = $this->googleUrl($profile);
        if ($localPath !== null) {
            $content = @file_get_contents($localPath, length: self::MAX_SIZE + 1);
        } elseif ($url !== null) {
            $content = $this->loadGoogleAvatar($url);
        } else {
            return null;
        }

        if (!is_string($content) || strlen($content) > self::MAX_SIZE) {
            return null;
        }
        $image = @getimagesizefromstring($content);
        if ($image === false || !in_array($image['mime'], self::IMAGE_TYPES, true)) {
            return null;
        }

        return ['content' => $content, 'mime' => $image['mime']];
    }

    private function localPath(Profile $profile): ?string
    {
        $filename = $profile->getAvatarFilename();
        if ($filename === null || preg_match('/\A[a-z0-9][a-z0-9_-]*\.(?:jpg|jpeg|png|webp)\z/i', $filename) !== 1) {
            return null;
        }
        $path = $this->projectDirectory.'/public/uploads/profiles/'.$filename;

        return is_file($path) && !is_link($path) ? $path : null;
    }

    private function googleUrl(Profile $profile): ?string
    {
        if ($profile->getUser()?->isCommunityGoogleAvatarReset()) {
            return null;
        }
        $url = $profile->getGoogleAvatarUrl();
        $parts = $url === null ? false : parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        return preg_match('/\Alh[0-9]+\.googleusercontent\.com\z/', strtolower($parts['host'] ?? '')) === 1 ? $url : null;
    }

    private function loadGoogleAvatar(string $url): ?string
    {
        try {
            $response = (new NoPrivateNetworkHttpClient($this->httpClient))->request('GET', $url, [
                'max_redirects' => 0,
                'max_duration' => 3,
                'buffer' => false,
                'on_progress' => static function (int $downloaded, int $size): void {
                    if (max($downloaded, $size) > self::MAX_SIZE) {
                        throw new TransportException('Avatar trop volumineux.');
                    }
                },
            ]);

            return $response->getStatusCode() === 200 ? $response->getContent() : null;
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
