<?php

declare(strict_types=1);

namespace Icmbio\ValidateRegister\Validator;

use Generator;

class StructureSpreadsheetData
{
    /** @var array<int, array<int, mixed>> */
    protected array $worksheet = [];
    /** @var array<int, string> */
    protected array $headers = [];
    /** @var array<string, true> */
    protected array $repeatGroupKeys = [];
    protected ?int $recordStartColumnIndex = null;
    /** @var array<int, int> */
    protected array $structuredRowLines = [];
    protected bool $shouldStructure = false;
    protected int $currentNormalizedRowLine = 0;

    /**
     * @param array<int, array<int, mixed>> $worksheet
     * @param array<int, string> $repeatGroupKeys
     */
    public function __construct(array $worksheet, array $repeatGroupKeys = [])
    {
        $this->worksheet = array_values($worksheet);
        $this->headers = $this->worksheet[0] ?? [];
        $this->recordStartColumnIndex = $this->findHeaderIndex('uc');
        foreach ($repeatGroupKeys as $groupKey) {
            if (! is_string($groupKey) || $groupKey === '') {
                continue;
            }

            $this->repeatGroupKeys[$groupKey] = true;
        }
    }

    public function estruture(): self
    {
        $this->shouldStructure = true;

        return $this;
    }

    /** @return array<int, mixed> */
    public function toArray(): array
    {
        if ($this->shouldStructure) {
            return iterator_to_array($this->structuredCollections(), false);
        }

        return $this->output();
    }

    /**
     * @return array<int, int>
     */
    public function structuredRowLines(): array
    {
        if ($this->shouldStructure && $this->structuredRowLines === []) {
            iterator_to_array($this->structuredCollections(), false);
        }

        return $this->structuredRowLines;
    }

    /** @return array<int, array<int, mixed>> */
    public function output(): array
    {
        return [
            $this->headers,
            ...iterator_to_array($this->normalizedRows(), false),
        ];
    }

    /** @return Generator<int, array<int, mixed>> */
    protected function normalizedRows(): Generator
    {
        // Some exported spreadsheets contain only the header row and start the
        // first register on row 2. The original template format has a second
        // row with labels, so keep supporting both layouts.
        $rows = array_slice($this->worksheet, $this->dataStartIndex());
        $currentModel = null;
        $currentModelLine = null;
        $numCols = count($this->headers);
        $lineNumber = $this->dataStartIndex() + 1;

        foreach ($rows as $row) {
            $row = array_pad($row, $numCols, null);
            $isModel = $this->isModelRow($row);

            if ($isModel) {
                if ($currentModel !== null) {
                    $this->currentNormalizedRowLine = $currentModelLine ?? 0;
                    yield $currentModel;
                }

                $currentModel = $row;
                $currentModelLine = $lineNumber;
                $lineNumber++;
                continue;
            }

            if ($currentModel === null) {
                $lineNumber++;
                continue;
            }

            $currentModel = $this->mergeRow($currentModel, $row);
            $lineNumber++;
        }

        if ($currentModel !== null) {
            $this->currentNormalizedRowLine = $currentModelLine ?? 0;
            yield $currentModel;
        }
    }

    protected function dataStartIndex(): int
    {
        if (! isset($this->worksheet[1]) || ! is_array($this->worksheet[1])) {
            return 1;
        }

        $nonEmptyCells = 0;
        foreach ($this->worksheet[1] as $cell) {
            if (! $this->isEmptyCell($cell)) {
                $nonEmptyCells++;
            }
        }

        // A label row normally fills most of the columns. A sparse second row
        // is a register row in spreadsheets exported without labels.
        return $nonEmptyCells >= (int) ceil(count($this->headers) * 0.5) ? 2 : 1;
    }

    /** @param array<int, mixed> $row */
    protected function isModelRow(array $row): bool
    {
        if ($this->recordStartColumnIndex !== null) {
            return ! $this->isEmptyCell($row[$this->recordStartColumnIndex] ?? null);
        }

        foreach ($row as $index => $cell) {
            if ($this->isEmptyCell($cell)) {
                continue;
            }

            return $index === 0;
        }

        return false;
    }

    protected function findHeaderIndex(string $headerName): ?int
    {
        foreach ($this->headers as $index => $header) {
            if (is_string($header) && trim($header) === $headerName) {
                return $index;
            }
        }

        return null;
    }

    /** @return Generator<int, array<string, mixed>> */
    protected function structuredCollections(): Generator
    {
        foreach ($this->normalizedRows() as $row) {
            $this->structuredRowLines[] = $this->currentNormalizedRowLine;
            yield $this->structureRow($row);
        }
    }

    /**
     * @param array<int, mixed> $modelRow
     * @param array<int, mixed> $currentRow
     * @return array<int, mixed>
     */
    protected function mergeRow(array $modelRow, array $currentRow): array
    {
        $numCols = count($this->headers);
        $currentRow = array_pad($currentRow, $numCols, null);
        $groupedIndices = $this->groupedColumnIndices();
        $processedIndices = [];

        foreach ($groupedIndices as $groupKey => $indices) {
            $isRepeatGroup = $this->isRepeatGroup($groupKey);
            $groupHasValuesInCurrentRow = false;
            $groupAlreadyExpanded = false;
            $groupHasNestedValuesInCurrentRow = false;
            $groupHasParentValuesInCurrentRow = false;

            foreach ($indices as $index) {
                $isNestedColumn = $this->isNestedGroupColumn($groupKey, $index);

                if (! $this->isEmptyCell($currentRow[$index] ?? null)) {
                    $groupHasValuesInCurrentRow = true;
                    if ($isNestedColumn) {
                        $groupHasNestedValuesInCurrentRow = true;
                    } else {
                        $groupHasParentValuesInCurrentRow = true;
                    }
                }

                if (is_array($modelRow[$index] ?? null)) {
                    $groupAlreadyExpanded = true;
                }
            }

            if (! $groupHasValuesInCurrentRow) {
                continue;
            }

            if (! $isRepeatGroup) {
                foreach ($indices as $index) {
                    $processedIndices[$index] = true;

                    if ($this->isEmptyCell($modelRow[$index] ?? null) && ! $this->isEmptyCell($currentRow[$index] ?? null)) {
                        $modelRow[$index] = $currentRow[$index];
                    }
                }

                continue;
            }

            $shouldPropagateParentValues = $groupHasNestedValuesInCurrentRow && ! $groupHasParentValuesInCurrentRow;

            foreach ($indices as $index) {
                $processedIndices[$index] = true;
                $cell = $currentRow[$index] ?? null;
                $isNestedColumn = $this->isNestedGroupColumn($groupKey, $index);

                if (! is_array($modelRow[$index])) {
                    $baseValue = $modelRow[$index] ?? null;
                    $modelRow[$index] = [$this->isEmptyCell($baseValue) ? null : $baseValue];
                }

                if (! $groupAlreadyExpanded && ! array_key_exists($index, $modelRow)) {
                    $modelRow[$index] = [null];
                }

                $valueToAppend = $this->isEmptyCell($cell) ? null : $cell;

                if ($valueToAppend === null && $shouldPropagateParentValues && ! $isNestedColumn) {
                    $valueToAppend = $this->lastNonEmptyValue($modelRow[$index]);
                }

                $modelRow[$index][] = $valueToAppend;
            }
        }

        for ($i = 0; $i < $numCols; $i++) {
            if (isset($processedIndices[$i])) {
                continue;
            }

            $cell = $currentRow[$i];

            if ($this->isEmptyCell($cell)) {
                continue;
            }

            if (array_key_exists($i, $modelRow) && ! $this->isEmptyCell($modelRow[$i])) {
                if (! $this->isRepeatGroup($this->groupKeyForHeaderIndex($i))) {
                    continue;
                }

                if (is_array($modelRow[$i])) {
                    $modelRow[$i][] = $cell;
                } else {
                    $modelRow[$i] = [$modelRow[$i], $cell];
                }

                continue;
            }

            $modelRow[$i] = $cell;
        }

        return $modelRow;
    }

    protected function groupKeyForHeaderIndex(int $index): string
    {
        $header = (string) ($this->headers[$index] ?? '');
        if (! str_contains($header, '/')) {
            return '';
        }

        [$groupKey] = explode('/', $header, 2);

        return $groupKey;
    }

    /**
     * @return array<string, list<int>>
     */
    protected function groupedColumnIndices(): array
    {
        $groups = [];

        foreach ($this->headers as $index => $header) {
            if (! str_contains($header, '/')) {
                continue;
            }

            [$groupKey] = explode('/', $header, 2);
            $groups[$groupKey][] = $index;
        }

        return $groups;
    }

    protected function isEmptyCell(mixed $cell): bool
    {
        if ($cell === null) {
            return true;
        }

        return is_string($cell) && trim($cell) === '';
    }

    /**
     * @param array<int, mixed> $row
     * @return array<string, mixed>
     */
    protected function structureRow(array $row): array
    {
        $row = array_pad($row, count($this->headers), null);
        $structured = [];
        $groupedColumns = [];

        foreach ($this->headers as $index => $header) {
            $cell = $row[$index] ?? null;

            if (! str_contains($header, '/')) {
                $structured[$header] = $cell;
                continue;
            }

            [$groupKey] = explode('/', $header, 2);
            $groupedColumns[$groupKey][] = [
                'header' => $header,
                'value' => $cell,
            ];
        }

        foreach ($groupedColumns as $groupKey => $columns) {
            $structured[$groupKey] = $this->buildGroupedValue($columns, $groupKey);
        }

        return $structured;
    }

    /**
     * @param array<int, array{header: string, value: mixed}> $columns
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    protected function buildGroupedValue(array $columns, string $groupKey): array
    {
        if (! $this->isRepeatGroup($groupKey)) {
            return $this->normalizeGroupedItem($this->buildRawGroupItem($columns), $groupKey);
        }

        return $this->buildGroupedItems($columns, $groupKey);
    }

    /**
     * @param array<int, array{header: string, value: mixed}> $columns
     * @return array<int, array<string, mixed>>
     */
    protected function buildGroupedItems(array $columns, string $groupKey): array
    {
        $itemCount = 1;

        foreach ($columns as $column) {
            if (is_array($column['value'])) {
                $itemCount = max($itemCount, count($column['value']));
            }
        }

        $items = [];
        $previousItem = null;

        for ($index = 0; $index < $itemCount; $index++) {
            $item = [];

            foreach ($columns as $column) {
                $value = $column['value'];
                $item[$column['header']] = is_array($value)
                    ? ($value[$index] ?? null)
                    : $value;
            }

            $item = $this->normalizeGroupedItem($item, $groupKey);
            $item = $this->propagateRepeatItemValues($item, $previousItem, $groupKey);

            if ($this->itemHasValue($item)) {
                $items[] = $item;
                $previousItem = $item;
            }
        }

        return $items;
    }

    /**
     * @param array<int, array{header: string, value: mixed}> $columns
     * @return array<string, mixed>
     */
    protected function buildRawGroupItem(array $columns): array
    {
        $item = [];

        foreach ($columns as $column) {
            $item[$column['header']] = $column['value'];
        }

        return $item;
    }

    /** @param array<string, mixed> $item */
    protected function itemHasValue(array $item): bool
    {
        foreach ($item as $value) {
            if (! $this->isEmptyCell($value)) {
                return true;
            }
        }

        return false;
    }

    protected function lastSegment(string $fieldPath): string
    {
        $segments = explode('/', $fieldPath);

        return (string) end($segments);
    }

    protected function isNestedGroupColumn(string $groupKey, int $index): bool
    {
        $header = (string) ($this->headers[$index] ?? '');

        if (! str_starts_with($header, $groupKey . '/')) {
            return false;
        }

        $segments = explode('/', $header);

        return count($segments) > 2;
    }

    protected function lastNonEmptyValue(array $values): mixed
    {
        for ($index = count($values) - 1; $index >= 0; $index--) {
            if (! $this->isEmptyCell($values[$index])) {
                return $values[$index];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    protected function normalizeGroupedItem(array $item, string $groupKey): array
    {
        $normalized = [];
        $nestedRepeatRows = [];

        foreach ($item as $fieldPath => $value) {
            if (! is_string($fieldPath) || ! str_starts_with($fieldPath, $groupKey . '/')) {
                $normalized[$fieldPath] = $value;
                continue;
            }

            $relativePath = substr($fieldPath, strlen($groupKey) + 1);
            $segments = explode('/', $relativePath);

            if (count($segments) <= 1) {
                $normalized[$segments[0]] = $value;
                continue;
            }

            $nestedRepeatKey = $segments[0];
            $nestedFieldPath = implode('/', array_slice($segments, 1));

            if (! array_key_exists($nestedRepeatKey, $nestedRepeatRows)) {
                $nestedRepeatRows[$nestedRepeatKey] = [];
            }

            if (! array_key_exists(0, $nestedRepeatRows[$nestedRepeatKey])) {
                $nestedRepeatRows[$nestedRepeatKey][0] = [];
            }

            $nestedRepeatRows[$nestedRepeatKey][0][$nestedFieldPath] = $value;
        }

        foreach ($nestedRepeatRows as $nestedRepeatKey => $rows) {
            $filteredRows = array_values(array_filter(
                $rows,
                fn (array $row): bool => $this->itemHasValue($row),
            ));

            if ($filteredRows !== []) {
                $normalized[$nestedRepeatKey] = $filteredRows;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed>|null $previousItem
     * @return array<string, mixed>
     */
    protected function propagateRepeatItemValues(array $item, ?array $previousItem, string $groupKey): array
    {
        if ($previousItem === null || ! $this->isRepeatGroup($groupKey)) {
            return $item;
        }

        foreach ($item as $fieldPath => $value) {
            if (! is_string($fieldPath)) {
                continue;
            }

            $relativePath = str_starts_with($fieldPath, $groupKey . '/')
                ? substr($fieldPath, strlen($groupKey) + 1)
                : null;

            if ($relativePath === null || str_contains($relativePath, '/')) {
                continue;
            }

            if (! $this->isEmptyCell($value)) {
                continue;
            }

            $previousValue = $previousItem[$fieldPath] ?? null;
            if (! $this->isEmptyCell($previousValue)) {
                $item[$fieldPath] = $previousValue;
            }
        }

        return $item;
    }

    protected function isRepeatGroup(string $groupKey): bool
    {
        return isset($this->repeatGroupKeys[$groupKey]);
    }
}
