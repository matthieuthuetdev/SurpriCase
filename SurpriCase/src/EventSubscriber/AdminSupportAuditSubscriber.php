<?php

namespace App\EventSubscriber;

use App\Service\Database;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class AdminSupportAuditSubscriber implements EventSubscriberInterface
{
    private \PDO $pdo;

    public function __construct(Database $database)
    {
        $this->pdo = $database->pdo();
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onKernelResponse', -64]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        if (!$request->hasSession()) return;
        $requestId = filter_var($request->getSession()->get('admin_support_request_id'), FILTER_VALIDATE_INT);
        $adminId = filter_var($request->getSession()->get('user_id'), FILTER_VALIDATE_INT);
        if (!$requestId || !$adminId) return;

        $route = (string) $request->attributes->get('_route', '');
        if ($route === '' || str_starts_with($route, 'admin_support_') || $route === 'lottery_box_status') return;

        $path = preg_replace('~/[a-f0-9]{32,}~i', '/[masqué]', $request->getPathInfo()) ?? '/';
        $label = mb_substr($route.' — '.$path, 0, 255);
        $type = $request->isMethod('GET') || $request->isMethod('HEAD') ? 'page' : 'action';
        try {
            $statement = $this->pdo->prepare("INSERT INTO admin_support_events (request_id, event_type, route_name, page_label, http_method, response_status, created_at) SELECT r.id, ?, ?, ?, ?, ?, UTC_TIMESTAMP() FROM admin_support_requests r WHERE r.id = ? AND r.admin_user_id = ? AND r.status = 'active'");
            $statement->execute([$type, mb_substr($route, 0, 160), $label, mb_substr($request->getMethod(), 0, 8), $event->getResponse()->getStatusCode(), $requestId, $adminId]);
        } catch (\Throwable) {
            // The account support feature must never break the page being viewed.
        }
    }
}
