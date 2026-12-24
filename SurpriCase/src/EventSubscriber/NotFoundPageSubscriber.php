<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

final class NotFoundPageSubscriber implements EventSubscriberInterface
{
    public function __construct(private string $projectDir)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', -200]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) return;

        $request = $event->getRequest();
        if (!($event->getThrowable() instanceof NotFoundHttpException) || $request->attributes->has('_route')) return;

        if ($request->isXmlHttpRequest() || $request->getPreferredFormat() === 'json' || str_starts_with($request->getPathInfo(), '/api/')) {
            $event->setResponse(new JsonResponse(['error' => 'Cette page est introuvable.'], Response::HTTP_NOT_FOUND));
            return;
        }

        $basePath = rtrim($request->getBasePath(), '/');
        $homeUrl = ($basePath ?: '').'/';
        $logoUrl = ($basePath ?: '').'/images/logo.png';
        $releaseInfo = require $this->projectDir.'/config/releases.php';
        $appVersion = (string) ($releaseInfo['current'] ?? '');
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        ob_start();
        require $this->projectDir.'/templates/error_404.php';
        $html = (string) ob_get_clean();

        $event->setResponse(new Response($html, Response::HTTP_NOT_FOUND, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]));
    }
}
