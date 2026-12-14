<?php

declare(strict_types=1);

namespace FGTCLB\FileRequiredAttributes\Event;

use TYPO3\CMS\Core\Utility\MathUtility;

final class PostRequiredFieldCheckEvent
{
    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $requiredColumns
     * @param int|string|null $recordId The uid of an existing reference (int, or a numeric string
     *                                  as the DataHandler accepts it), the "NEW…" placeholder of a
     *                                  new one.
     */
    public function __construct(
        private readonly array $data,
        private array $requiredColumns,
        private readonly int|string|null $recordId = null,
    ) {}

    /**
     * Data of the datamap, which may contain only some of the fields of the reference.
     *
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * The uid of an existing reference, to read fields a partial datamap lacks from the stored record,
     * or the "NEW…" placeholder of a new reference. Null when the dispatcher did not tell. The hook
     * always passes an existing reference as int.
     */
    public function getRecordId(): int|string|null
    {
        return $this->recordId;
    }

    /**
     * Decided like the DataHandler does: an id that is not an integer is a placeholder of a new record.
     * Without a record id the reference is not considered new.
     */
    public function isNewRecord(): bool
    {
        return $this->recordId !== null && !MathUtility::canBeInterpretedAsInteger($this->recordId);
    }

    /**
     * @return array<int, string>
     */
    public function getRequiredColumns(): array
    {
        return $this->requiredColumns;
    }

    /**
     * @param array<int, string> $requiredColumns
     */
    public function setRequiredColumns(array $requiredColumns): void
    {
        $this->requiredColumns = $requiredColumns;
    }
}
