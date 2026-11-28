<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Flushes deferred AI auto-enrichment jobs queued during HTTP/CLI uploads after the response
 * has been sent (`kernel.terminate` / `console.terminate`).
 *
 * Kept separate from `MetadataSyncListener` so `DetectExternalVotersPass` can unsubscribe it
 * completely whenever no profile enables `ai.auto_enrich_on_upload`, achieving zero terminate
 * listener overhead on host application requests.
 */
final readonly class DeferredEnrichmentTerminateListener implements EventSubscriberInterface
{
    public function __construct(
        private MetadataSyncListener $metadataSyncListener,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        $events = [
            KernelEvents::TERMINATE => ['onTerminate', -1024],
        ];
        if (class_exists('Symfony\\Component\\Console\\ConsoleEvents')) {
            $events['console.terminate'] = ['onTerminate', -1024];
        }

        return $events;
    }

    public function onTerminate(): void
    {
        $this->metadataSyncListener->onTerminate();
    }
}
