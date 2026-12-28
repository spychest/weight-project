<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
final readonly class PrivateNavigationSubscriber
{
    public function __construct(private Security $security)
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $path = $event->getRequest()->getPathInfo();
        if ($this->security->getUser() !== null || preg_match('~^/(?:community|notifications|admin/community|account|logout)(?:/|$)~', $path) === 1) {
            $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
        }
    }
}
