<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class MaintenanceSubscriber implements EventSubscriberInterface
{
    public function __construct(private string $projectDir)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 1024]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if ($request->getPathInfo() === '/maintenance/status') {
            $active = $this->maintenanceEnabled();
            $event->setResponse(new JsonResponse(['maintenance' => $active], $active ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK, [
                'Cache-Control' => 'no-store, private',
                'Retry-After' => $active ? '2' : '0',
            ]));
            return;
        }

        if (!$this->maintenanceEnabled() || $this->isHealthCheck($request)) {
            return;
        }

        $target = $this->returnTarget($request);
        $pollUrl = $request->getBasePath().'/maintenance/status';
        $targetJson = json_encode($target, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        $pollJson = json_encode($pollUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Mise à jour en cours — SurpriCase</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#fff9f6;color:#352a2b;font:16px/1.6 system-ui,sans-serif}.card{width:min(640px,calc(100% - 40px));box-sizing:border-box;padding:38px;border:1px solid #ead8d5;border-radius:22px;background:white;box-shadow:0 16px 55px #4b182018}h1{margin:.3em 0;color:#9e3046;font-size:clamp(1.7rem,5vw,2.4rem)}p{color:#665b5c}.spinner{width:26px;height:26px;border:3px solid #f0d7d4;border-top-color:#a33149;border-radius:50%;animation:spin .8s linear infinite}@keyframes spin{to{transform:rotate(360deg)}}.status{display:flex;align-items:center;gap:12px;margin-top:24px;color:#8c3447;font-weight:600}.small{font-size:.92rem}</style></head><body><main class="card"><div aria-hidden="true" style="font-size:1.05rem;font-weight:700;letter-spacing:.04em;color:#9e3046">SurpriCase</div><h1>Une mise à jour est en cours</h1><p>Le site installe une mise à jour. Cela devrait prendre moins d’une minute. Merci de patienter : vous serez automatiquement redirigé vers la page que vous souhaitiez consulter dès la fin de l’intervention.</p><p class="small">Désolé pour ce petit désagrément. Vos calendriers, photos et informations déjà enregistrés sont conservés. Si vous veniez de valider un formulaire, son envoi a été interrompu pendant la mise à jour : vérifiez son état après votre retour avant de le renvoyer.</p><div class="status"><span class="spinner" aria-hidden="true"></span><span id="status">Vérification de la reprise du site…</span></div></main><script>const target='.$targetJson.';const endpoint='.$pollJson.';async function check(){try{const r=await fetch(endpoint,{cache:"no-store",headers:{"Accept":"application/json"}});if(r.ok){const s=await r.json();if(!s.maintenance){document.getElementById("status").textContent="Le site est de nouveau disponible. Redirection…";location.replace(target);return;}}}catch(e){}setTimeout(check,2000)}setTimeout(check,2000);</script></body></html>';
        $event->setResponse(new Response($html, Response::HTTP_SERVICE_UNAVAILABLE, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Retry-After' => '30',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]));
    }

    private function maintenanceEnabled(): bool
    {
        if (is_file($this->projectDir.'/var/maintenance-active')) {
            return true;
        }

        $value = $_SERVER['MAINTENANCE'] ?? $_ENV['MAINTENANCE'] ?? getenv('MAINTENANCE');

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    private function isHealthCheck(Request $request): bool
    {
        $tokenFile = $this->projectDir.'/var/maintenance-health-token';
        if (!is_file($tokenFile) || $request->getPathInfo() !== '/') {
            return false;
        }

        $expected = trim((string) @file_get_contents($tokenFile));
        $provided = (string) $request->headers->get('X-SurpriCase-Maintenance-Check', '');

        return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
    }

    private function returnTarget(Request $request): string
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            return $this->safeLocalTarget($request->getRequestUri());
        }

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
