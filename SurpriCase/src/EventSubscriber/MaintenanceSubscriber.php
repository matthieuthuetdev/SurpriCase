<?php

namespace App\EventSubscriber;

use App\Service\SiteMaintenanceService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class MaintenanceSubscriber implements EventSubscriberInterface
{
    public function __construct(private string $projectDir, private SiteMaintenanceService $maintenance)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 1024]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        $state = $this->maintenance->state();
        $scheduledActive = (bool) ($state['active'] ?? false);
        $legacyActive = $this->maintenance->legacyMaintenanceEnabled();
        $active = $scheduledActive || $legacyActive;
        $admin = $active ? $this->maintenance->isAdministrator($request) : false;
        $allowRecipients = !$legacyActive && ($state['access'] ?? 'block_recipients') === 'allow_recipients';
        $recipientPath = $this->maintenance->isRecipientCalendarPath($request->getPathInfo());
        $bypassed = $active && ($admin || ($allowRecipients && $recipientPath));

        if ($request->getPathInfo() === '/maintenance/status') {
            $payload = $scheduledActive && !$legacyActive
                ? ['maintenance' => true, 'bypassed' => $admin, 'allowRecipients' => $allowRecipients, 'endsAt' => (int) $state['ends_at'], 'reason' => (string) $state['reason'], 'updates' => $state['updates']]
                : ['maintenance' => $active, 'bypassed' => $admin, 'allowRecipients' => false];
            $event->setResponse(new JsonResponse($payload, $active && !$admin ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK, [
                'Cache-Control' => 'no-store, private',
                'Retry-After' => $active ? '3' : '0',
                'X-SurpriCase-Maintenance-Response' => '1',
            ]));
            return;
        }

        if (!$active || $bypassed || $this->isHealthCheck($request)) return;
        $target = $this->returnTarget($request);
        $pollUrl = $request->getBasePath().'/maintenance/status';
        $html = $this->maintenancePage($target, $pollUrl, $state, $scheduledActive && !$legacyActive);
        $event->setResponse(new Response($html, Response::HTTP_SERVICE_UNAVAILABLE, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Retry-After' => '3',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-SurpriCase-Maintenance-Response' => '1',
        ]));
    }

    private function maintenancePage(string $target, string $pollUrl, ?array $state, bool $scheduled): string
    {
        $end = $scheduled ? (int) ($state['ends_at'] ?? 0) : 0;
        $reason = $scheduled ? (string) ($state['reason'] ?? '') : 'Une mise à jour technique est en cours.';
        $updates = $scheduled && is_array($state['updates'] ?? null) ? $state['updates'] : [];
        ob_start();
        require $this->projectDir.'/templates/maintenance_page.php';
        return (string) ob_get_clean();
    }

    private function isHealthCheck(Request $request): bool
    {
        $tokenFile = $this->projectDir.'/var/maintenance-health-token';
        if (!is_file($tokenFile) || $request->getPathInfo() !== '/') return false;
        $expected = trim((string) @file_get_contents($tokenFile));
        $provided = (string) $request->headers->get('X-SurpriCase-Maintenance-Check', '');
        return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
    }

    private function returnTarget(Request $request): string
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) return $this->safeLocalTarget($request->getRequestUri());
        $referer = (string) $request->headers->get('referer', '');
        if ($referer !== '') {
            $parts = parse_url($referer);
            if (is_array($parts) && isset($parts['host']) && strcasecmp($parts['host'], $request->getHost()) === 0) {
                return $this->safeLocalTarget(($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : ''));
            }
        }
        return $request->getBasePath().'/';
    }

    private function safeLocalTarget(string $target): string
    {
        return str_starts_with($target, '/') && !str_starts_with($target, '//') ? $target : '/';
    }
}
