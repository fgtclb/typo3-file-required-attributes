<?php

declare(strict_types=1);

namespace FGTCLB\FileRequiredAttributes\Tests\Functional\Hooks;

use FGTCLB\FileRequiredAttributes\Event\PostRequiredFieldCheckEvent;
use FGTCLB\FileRequiredAttributes\Hooks\FileReferenceRequiredFieldsHook;
use FGTCLB\FileRequiredAttributes\Tests\Functional\AbstractFunctionalTestCase;
use FGTCLB\TestRequiredAttributes\EventListener\RecordedEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The event tells a listener which reference its data belongs to, so the listener can read what a
 * partial datamap does not contain.
 */
final class PostRequiredFieldCheckEventTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/DataSet/Files.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/DataSet/AudioFiles.csv');
        $this->importCSVDataSet(__DIR__ . '/Fixtures/ExistingReferences.csv');
        $this->setUpBackendUser(1);
        RecordedEvents::$recordIds = [];
    }

    protected function tearDown(): void
    {
        RecordedEvents::$recordIds = [];
        parent::tearDown();
    }

    #[Test]
    public function eventWithoutRecordIdHasNoRecordId(): void
    {
        $subject = new PostRequiredFieldCheckEvent([], []);

        self::assertNull($subject->getRecordId());
        self::assertFalse($subject->isNewRecord());
    }

    #[Test]
    public function eventKnowsAnExistingRecordId(): void
    {
        $subject = new PostRequiredFieldCheckEvent([], [], 12);

        self::assertSame(12, $subject->getRecordId());
        self::assertFalse($subject->isNewRecord());
    }

    /**
     * @return array<string, array{int|string|null, bool}>
     */
    public static function recordIdDataProvider(): array
    {
        return [
            'integer' => [12, false],
            'numeric string' => ['12', false],
            'placeholder' => ['NEW1', true],
            'other non-integer string' => ['abc', true],
            'null' => [null, false],
        ];
    }

    #[Test]
    #[DataProvider('recordIdDataProvider')]
    public function isNewRecordIsDecidedLikeTheDataHandlerDoes(int|string|null $recordId, bool $expected): void
    {
        self::assertSame($expected, (new PostRequiredFieldCheckEvent([], [], $recordId))->isNewRecord());
    }

    #[Test]
    public function eventKnowsANewRecordId(): void
    {
        $subject = new PostRequiredFieldCheckEvent([], [], 'NEW1');

        self::assertSame('NEW1', $subject->getRecordId());
        self::assertTrue($subject->isNewRecord());
    }

    #[Test]
    public function existingReferenceIsPassedToTheEventWithItsUid(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(
            [
                'sys_file_reference' => [
                    '2' => [
                        'title' => 'changed',
                    ],
                ],
            ],
            []
        );
        $dataHandler->process_datamap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame([2], RecordedEvents::$recordIds);
    }

    #[Test]
    public function referenceGivenByTableAndUidKeyIsPassedToTheEventAsInteger(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(
            [
                'sys_file_reference' => [
                    'sys_file_reference_2' => [
                        'title' => 'changed',
                    ],
                ],
            ],
            []
        );
        $this->get(FileReferenceRequiredFieldsHook::class)->processDatamap_beforeStart($dataHandler);

        self::assertSame([2], RecordedEvents::$recordIds);
        self::assertFalse((new PostRequiredFieldCheckEvent([], [], RecordedEvents::$recordIds[0]))->isNewRecord());
    }

    #[Test]
    public function newReferenceIsPassedToTheEventWithItsPlaceholder(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(
            [
                'sys_file_reference' => [
                    'NEW1' => [
                        'pid' => 1,
                        'uid_local' => 1,
                        'uid_foreign' => 1,
                        'tablenames' => 'pages',
                        'fieldname' => 'media',
                    ],
                ],
            ],
            []
        );
        $dataHandler->process_datamap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(['NEW1'], RecordedEvents::$recordIds);
    }

    #[Test]
    public function listenerCanDropRequiredColumnsOfAPartialDatamapByReadingTheStoredRecord(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(
            [
                'sys_file_reference' => [
                    '3' => [
                        'sorting_foreign' => 10,
                    ],
                ],
            ],
            []
        );
        $dataHandler->process_datamap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(0, $this->fetchHidden(3));
    }

    #[Test]
    public function hiddenReferenceIsFoundByTheListenerAndStaysVisibleWhenUnhidden(): void
    {
        self::assertSame(1, $this->fetchHidden(5));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(
            [
                'sys_file_reference' => [
                    '5' => [
                        'hidden' => 0,
                    ],
                ],
            ],
            []
        );
        $dataHandler->process_datamap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(0, $this->fetchHidden(5));
    }

    #[Test]
    public function requiredColumnsStayInForceForAPartialDatamapOfAnotherStoredRecord(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(
            [
                'sys_file_reference' => [
                    '4' => [
                        'sorting_foreign' => 10,
                    ],
                ],
            ],
            []
        );
        $dataHandler->process_datamap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(1, $this->fetchHidden(4));
    }

    private function fetchHidden(int $uid): int
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable('sys_file_reference');
        $queryBuilder->getRestrictions()->removeAll();
        $hidden = $queryBuilder
            ->select('hidden')
            ->from('sys_file_reference')
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT))
            )
            ->executeQuery()
            ->fetchOne();

        return (int)$hidden;
    }
}
