<?php

declare(strict_types=1);

namespace FGTCLB\FileRequiredAttributes\Hooks;

use Doctrine\DBAL\Driver\Exception;
use FGTCLB\FileRequiredAttributes\Event\PostRequiredFieldCheckEvent;
use FGTCLB\FileRequiredAttributes\Exception\InvalidFileReferenceException;
use FGTCLB\FileRequiredAttributes\Utility\RequiredColumnsUtility;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\EventDispatcher\EventDispatcher;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;
use TYPO3\CMS\Core\Utility\StringUtility;

final class FileReferenceRequiredFieldsHook
{
    public function __construct(
        private readonly EventDispatcher $eventDispatcher,
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    /**
     * @throws Exception
     */
    public function processDatamap_beforeStart(
        DataHandler $dataHandler
    ): void {
        if (empty($dataHandler->datamap['sys_file_reference'])) {
            return;
        }
        $data = [
            'sys_file_metadata' => [],
        ];
        $requiredColumnsMatrix = RequiredColumnsUtility::getRequiredColumnsFromTCA();
        // One metadata record per file, even if several new references to it give a value.
        $newMetadataUids = [];

        foreach ($dataHandler->datamap['sys_file_reference'] as $id => $reference) {
            $fileId = null;
            // Existing references reach the event as int, new ones keep their "NEW…" placeholder.
            $recordId = $id;
            // ID set, we have an original record
            if (MathUtility::canBeInterpretedAsInteger($id)) {
                $originalReference = $this->detectReference((int)$id);
            } elseif // string starts with NEW, relation new created
            (str_starts_with((string)$id, 'NEW')) {
                if (MathUtility::canBeInterpretedAsInteger($reference['uid_local'])) {
                    $fileId = $reference['uid_local'];
                } else {
                    [, $fileId] = BackendUtility::splitTable_Uid((string)$reference['uid_local']);
                    if (!MathUtility::canBeInterpretedAsInteger($fileId)) {
                        throw new InvalidFileReferenceException(
                            sprintf('Given file reference "%s" not usable', $reference['uid_local']),
                            1684163297042
                        );
                    }
                    $fileId = (int)$fileId;
                }
                $originalReference = [];
            } // fallback to table_id and split
            else {
                [, $idSplit] = BackendUtility::splitTable_Uid((string)$id);
                $recordId = (int)$idSplit;
                $originalReference = $this->detectReference($recordId);
            }
            if (array_key_exists('uid_local', $originalReference)) {
                $fileId = $originalReference['uid_local'];
            }

            if ($fileId === null) {
                // Cleanup, if one of the fields is set. Should NEVER be passed
                foreach ($requiredColumnsMatrix as $requiredColumns) {
                    foreach ($requiredColumns as $requiredColumn) {
                        if (!$this->isFieldPartOfReference($requiredColumn)) {
                            unset($dataHandler->datamap['sys_file_reference'][$id][$requiredColumn]);
                        }
                    }
                }
                continue;
            }

            $originalFile = $this->getFileRecord($fileId);
            $requiredColumns = $requiredColumnsMatrix[$originalFile['type']] ?? [];

            /** @var PostRequiredFieldCheckEvent $event */
            $event = $this->eventDispatcher->dispatch(
                new PostRequiredFieldCheckEvent(
                    $reference,
                    $requiredColumns,
                    $recordId
                )
            );
            $requiredColumns = $event->getRequiredColumns();

            // Skip required field check
            if ($requiredColumns === []) {
                continue;
            }

            $sysFileMetaData = $this->detectSysFileMetadataRecord($fileId);
            if ($sysFileMetaData === null) {
                $newMetadataUids[$fileId] ??= StringUtility::getUniqueId('NEW');
                $sysFileMetaData = [
                    'file' => $fileId,
                    'uid' => $newMetadataUids[$fileId],
                ];
            }
            // Values another reference of this datamap gives for the file count as well.
            $sysFileMetaData = array_merge(
                $sysFileMetaData,
                $data['sys_file_metadata'][(string)$sysFileMetaData['uid']] ?? []
            );
            $missingColumns = [];
            foreach ($requiredColumns as $requiredColumn) {
                if ($this->isFieldPartOfReference($requiredColumn)) {
                    // A reference value of null means "use the value of the metadata".
                    $value = array_key_exists($requiredColumn, $reference)
                        ? $reference[$requiredColumn]
                        : ($originalReference[$requiredColumn] ?? null);
                    if (RequiredColumnsUtility::isValueMissing($requiredColumn, $value ?? $sysFileMetaData[$requiredColumn] ?? null)) {
                        $missingColumns[] = $requiredColumn;
                    }
                } else {
                    $value = $sysFileMetaData[$requiredColumn] ?? null;
                    if (isset($reference[$requiredColumn])) {
                        $value = $reference[$requiredColumn];
                        $metadataUid = (string)$sysFileMetaData['uid'];
                        $data['sys_file_metadata'][$metadataUid][$requiredColumn] = $value;
                        // A metadata record created here needs to know its file.
                        if (!MathUtility::canBeInterpretedAsInteger($metadataUid)) {
                            $data['sys_file_metadata'][$metadataUid]['pid'] = 0;
                            $data['sys_file_metadata'][$metadataUid]['file'] = $fileId;
                        }
                    }
                    if (RequiredColumnsUtility::isValueMissing($requiredColumn, $value)) {
                        $missingColumns[] = $requiredColumn;
                    }
                    // force unsetting virtual field
                    // isset would not match
                    // when value is empty or null,
                    // but removal must be enforced
                    if (array_key_exists($requiredColumn, $dataHandler->datamap['sys_file_reference'][$id])) {
                        unset($dataHandler->datamap['sys_file_reference'][$id][$requiredColumn]);
                    }
                }
            }

            if (
                $missingColumns !== []
                && (
                    !isset($dataHandler->datamap['sys_file_reference'][$id]['hidden'])
                    || $dataHandler->datamap['sys_file_reference'][$id]['hidden'] == 0
                )
            ) {
                $dataHandler->datamap['sys_file_reference'][$id]['hidden'] = 1;
                /** @var array<string, mixed> $sysFile */
                $sysFile = BackendUtility::getRecord(
                    'sys_file',
                    $sysFileMetaData['file']
                );

                $missingColumnsLabels = [];
                foreach ($missingColumns as $missingColumn) {
                    $missingColumnsLabels[] = $this->getLanguageService()->sL(
                        $GLOBALS['TCA']['sys_file_metadata']['columns'][$missingColumn]['label']
                    );
                }

                // DataHandler called in CLI mode, too.
                // To prevent a message overflow, while
                // import, check for environment
                if (!Environment::isCli()) {
                    $message = GeneralUtility::makeInstance(
                        FlashMessage::class,
                        sprintf(
                            $this->getLanguageService()->sL(
                                'LLL:EXT:file_required_attributes/Resources/Private/Language/locallang_be.xlf:sys_file_reference.global.notSet.body'
                            ),
                            $sysFile['name'],
                            implode('", "', $missingColumnsLabels)
                        ),
                        $this->getLanguageService()->sL(
                            'LLL:EXT:file_required_attributes/Resources/Private/Language/locallang_be.xlf:sys_file_reference.global.notSet.header'
                        ),
                        ContextualFeedbackSeverity::WARNING,
                        true
                    );

                    $flashMessageService = GeneralUtility::makeInstance(FlashMessageService::class);
                    $messageQueue = $flashMessageService->getMessageQueueByIdentifier();
                    $messageQueue->addMessage($message);
                }
            }
        }
        if ($data['sys_file_metadata'] !== []) {
            ArrayUtility::mergeRecursiveWithOverrule($dataHandler->datamap, $data);
        }
    }

    /**
     * @param int|string $field
     * @return array<int|string, mixed>|null
     * @throws Exception
     */
    private function detectSysFileMetadataRecord(mixed $field): ?array
    {
        if (MathUtility::canBeInterpretedAsInteger($field)) {
            $id = (int)$field;
        } else {
            [, $id] = BackendUtility::splitTable_Uid((string)$field);
        }

        $db = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('sys_file_metadata');
        $result = $db->select(
            ['*'],
            'sys_file_metadata',
            [
                'file' => $id,
            ]
        );
        $metaData = $result->fetchAssociative();

        return $metaData ?: null;
    }

    /**
     * @return array<int|string, mixed>
     * @throws Exception
     */
    private function detectReference(int $id): array
    {
        $db = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('sys_file_reference');
        $db->getRestrictions()->removeByType(HiddenRestriction::class);
        $result = $db
            ->select('*')
            ->from('sys_file_reference')
            ->where(
                $db->expr()->eq('uid', $db->createNamedParameter($id, Connection::PARAM_INT))
            );
        $reference = $result->executeQuery()->fetchAssociative();

        return $reference ?: [];
    }

    /**
     * A column virtual fields add to the reference has a database column there too, but its value
     * belongs to the metadata.
     */
    private function isFieldPartOfReference(string $field): bool
    {
        if (in_array($field, RequiredColumnsUtility::getGlobalColumnsFromTCA(), true)) {
            return false;
        }
        return in_array($field, $this->getSysFileReferenceFieldNames(), true);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function getFileRecord(int $fileId): array
    {
        return BackendUtility::getRecord(
            'sys_file',
            $fileId
        ) ?? [];
    }

    private function getLanguageService(): LanguageService
    {
        return $this->languageServiceFactory
            ->createFromUserPreferences($GLOBALS['BE_USER'] ?? null);
    }

    /**
     * @return string[]
     */
    private function getSysFileReferenceFieldNames(): array
    {
        return GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('sys_file_reference')
            ->getSchemaInformation()
            ->listTableColumnNames('sys_file_reference');
    }
}
