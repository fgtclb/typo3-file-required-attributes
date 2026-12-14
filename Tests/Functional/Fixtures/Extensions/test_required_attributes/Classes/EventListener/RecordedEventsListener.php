<?php

declare(strict_types=1);

namespace FGTCLB\TestRequiredAttributes\EventListener;

use FGTCLB\FileRequiredAttributes\Event\PostRequiredFieldCheckEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;

/**
 * Remembers the record id of every event, the way an integrator's listener would look at it.
 */
#[AsEventListener('test-required-attributes/recorded-events')]
final class RecordedEventsListener
{
    public function __invoke(PostRequiredFieldCheckEvent $event): void
    {
        RecordedEvents::$recordIds[] = $event->getRecordId();
    }
}
