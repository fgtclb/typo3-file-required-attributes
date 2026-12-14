<?php

declare(strict_types=1);

namespace FGTCLB\TestRequiredAttributes\EventListener;

/**
 * Collects the record ids the listeners of the fixture extension were called with, so a functional
 * test can read what the hook passed to the event.
 */
final class RecordedEvents
{
    /**
     * @var array<int, int|string|null>
     */
    public static array $recordIds = [];
}
