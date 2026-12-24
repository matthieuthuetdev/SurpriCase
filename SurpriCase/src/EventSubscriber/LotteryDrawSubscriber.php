<?php

namespace App\EventSubscriber;

use App\Service\LotteryDrawService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class LotteryDrawSubscriber implements EventSubscriberInterface
{
    public function __construct(private LotteryDrawService $lotteryDraw)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', -64]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $this->lotteryDraw->drawIfDue();
    }
}
