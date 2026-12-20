<?php

namespace App\EventSubscriber;

use App\Service\ErrorReporter;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class ServerErrorSubscriber implements EventSubscriberInterface
{
    public function __construct(private ErrorReporter $errorReporter)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Capture the original throwable before Symfony's ErrorListener
            // handles it and stops propagation by setting an error response.
            KernelEvents::EXCEPTION => ['onKernelException', 128],
            KernelEvents::RESPONSE => ['onKernelResponse', -128],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $statusCode = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;
        if ($statusCode < 500) {
            return;
        }

        $this->errorReporter->report($exception, $event->getRequest(), $statusCode);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if ($response->headers->get('X-SurpriCase-Maintenance-Response') === '1') {
            return;
        }

        $statusCode = $response->getStatusCode();
        if ($statusCode < 500 || $request->attributes->getBoolean('_surpricase_error_reported')) {
            return;
        }

        $this->errorReporter->report(
            new \RuntimeException('The application returned an HTTP 5xx response without an uncaught exception.'),
            $request,
            $statusCode,
        );
    }
}
