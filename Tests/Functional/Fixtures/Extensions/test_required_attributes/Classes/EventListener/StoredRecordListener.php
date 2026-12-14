<?php

declare(strict_types=1);

namespace FGTCLB\TestRequiredAttributes\EventListener;

use FGTCLB\FileRequiredAttributes\Event\PostRequiredFieldCheckEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;

/**
 * Switches the required check off for an existing reference whose stored title is
 * "stored-required-check-skipped", even when the datamap does not contain the title. This is how a
 * listener uses the record id to read a field a partial datamap lacks.
 */
#[AsEventListener('test-required-attributes/stored-record')]
final class StoredRecordListener
{
    public function __construct(private readonly ConnectionPool $connectionPool) {}

    public function __invoke(PostRequiredFieldCheckEvent $event): void
    {
        if ($event->isNewRecord()) {
            return;
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        // A hidden reference has to be found too: unhiding it sends only the "hidden" field.
        $queryBuilder->getRestrictions()->removeByType(HiddenRestriction::class);
        $title = $queryBuilder
            ->select('title')
            ->from('sys_file_reference')
            ->where(
                $queryBuilder->expr()->eq(
                    'uid',
                    $queryBuilder->createNamedParameter($event->getRecordId(), Connection::PARAM_INT)
                )
            )
            ->executeQuery()
            ->fetchOne();
        if ($title !== 'stored-required-check-skipped') {
            return;
        }
        $event->setRequiredColumns([]);
    }
}
