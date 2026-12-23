<?php

declare(strict_types=1);

namespace Icmbio\ValidateRegister;

use Icmbio\ValidateRegister\Enums\DataCollectionSelectorKey;
use Icmbio\ValidateRegister\Validator\StructureSpreadsheetData;
use Icmbio\ValidateXpathExpression\Xpath;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

class DataCollectionSpreadsheetReviewPipeline
{
    private const SPREADSHEET_DATA_START_LINE = 3;
    private const COMPATIBILITY_MISMATCH_THRESHOLD = 0.8;
    protected static array $ignoredCompatibilityFieldNames = [
        'meta/instanceID',
        'starttime',
        'endtime',
        'deviceid',
        'devicephonenum',
        'subscriberid',
        'simid'
    ];
    protected static array $ignoredCompatibilityFieldTypes = [
        'calculate',
        'note',
        'hidden',
        'start',
        'end',
        'deviceid',
        'phonenumber',
    ];

    protected array $data_collection = [];
    protected array $validators = [];
    protected array $errors = [];
    protected array $dynamic_choices = [];
    protected array $form_definition = [];
    /** @var array<string, string> */
    protected array $choice_filters_by_field_path = [];
    protected ?XformSchema $xform_schema = null;
    protected array $uuid_field_paths = [];
    protected array $repeat_group_keys = [];
    protected array $structured_row_lines = [];
    protected array $spreadsheet_headers = [];
    protected array $ignored_compatibility_field_paths_by_type = [];
    protected ?TypeNormalizerRegistry $type_normalizers = null;
    protected bool $data_collection_prepared = false;
    protected bool $compatibility_checked = false;
    protected bool $compatibility_validation_enabled = true;

    public function setDataCollection(string $path): self
    {
        $this->data_collection = SpreadsheetReader::load($path);
        $this->spreadsheet_headers = $this->extractSpreadsheetHeaders($this->data_collection);
        $this->data_collection_prepared = false;
        $this->compatibility_checked = false;
        $this->errors = [];
        return $this;
    }

    public function transform(
        string|callable $fn,
        DataCollectionSelectorKey $selectorKey = DataCollectionSelectorKey::NAME,
        array $keys = []
    ): self {
        $indices = $this->resolveSelectedIndices($selectorKey, $keys);

        if ($indices === []) {
            return $this;
        }

        foreach ($this->data_collection as $rowIndex => $row) {
            foreach ($indices as $columnIndex) {
                if (! array_key_exists($columnIndex, $row) || $row[$columnIndex] === null) {
                    continue;
                }

                $this->data_collection[$rowIndex][$columnIndex] = $fn($row[$columnIndex]);
            }
        }

        $this->data_collection_prepared = false;

        return $this;
    }

    /**
     * @param array<int, string> $paths
     */
    public function fillMissingUuidFields(array $paths): self
    {
        $normalizedPaths = [];

        foreach ($paths as $path) {
            if (! is_string($path)) {
                continue;
            }

            $path = trim($path);
            if ($path === '') {
                continue;
            }

            $normalizedPaths[] = $path;
        }

        $this->uuid_field_paths = array_values(array_unique($normalizedPaths));
        $this->data_collection_prepared = false;

        return $this;
    }

    public function collection(): array
    {
        if ($this->xform_schema !== null) {
            $this->prepareDataCollection();

            return $this->data_collection;
        }

        if ($this->shouldStructureDataCollection()) {
            return (new StructureSpreadsheetData($this->data_collection, $this->repeat_group_keys))
                ->estruture()
                ->toArray();
        }

        return $this->data_collection;
    }

    public function process(): array
    {
        $this->prepareDataCollection();

        return $this->data_collection;
    }

    public function validateCollection(): self
    {
        if ($this->compatibility_validation_enabled && ! $this->compatibility_checked) {
            $compatibilityErrors = $this->validateSpreadsheetCompatibility();
            $this->compatibility_checked = true;

            if ($compatibilityErrors !== []) {
                $this->errors = array_merge($this->errors, $compatibilityErrors);

                return $this;
            }
        }

        $this->prepareDataCollection();
        $validationErrors = [];

        foreach ($this->data_collection as $index => $collection) {
            if (! is_array($collection)) {
                continue;
            }

            $sourceLine = $this->structured_row_lines[$index] ?? null;
            $validationErrors = array_merge(
                $validationErrors,
                ValidateCollectionData::createErrorsList($collection, $this->validators, $index, null, null, $sourceLine),
            );
        }

        $this->errors = array_merge($this->errors, $validationErrors);

        return $this;
    }

    public function validateCollectionFromJson(array $formDefinition = [], array $dynamicChoices = []): self
    {
        $this->form_definition = $formDefinition;
        $this->dynamic_choices = $dynamicChoices;
        $this->choice_filters_by_field_path = $this->collectChoiceFilters($formDefinition['children'] ?? []);
        $this->validators = CreateValidatorsStructure::build($formDefinition['children'] ?? [], $dynamicChoices);
        $this->xform_schema = isset($formDefinition['children']) && is_array($formDefinition['children'])
            ? XformSchema::fromArray($formDefinition)
            : null;
        $this->repeat_group_keys = $this->extractRepeatGroupKeys($formDefinition['children'] ?? []);
        $this->ignored_compatibility_field_paths_by_type = $this->collectIgnoredCompatibilityFieldPaths($formDefinition['children'] ?? []);
        $this->compatibility_checked = false;

        return $this;
    }

    public function enableCompatibilityValidation(bool $enabled = true): self
    {
        $this->compatibility_validation_enabled = $enabled;
        $this->compatibility_checked = false;

        return $this;
    }

    public function valid(): bool
    {
        return $this->errors === [];
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function formDefinition(): array
    {
        return $this->form_definition;
    }

    protected function resolveSelectedIndices(DataCollectionSelectorKey $selectorKey, array $keys): array
    {
        $indices = match ($selectorKey) {
            DataCollectionSelectorKey::INDICE => $this->resolveIndicesFromPosition($keys),
            DataCollectionSelectorKey::NAME => $this->resolveIndicesFromName($keys),
        };

        return array_values(array_unique($indices));
    }

    protected function resolveIndicesFromPosition(array $keys): array
    {
        $indices = [];

        foreach ($keys as $index) {
            if (! is_int($index) || $index < 0) {
                throw new InvalidArgumentException('Each "indice" entry must be a non-negative integer.');
            }

            $indices[] = $index;
        }

        return $indices;
    }

    protected function resolveIndicesFromName(array $keys): array
    {
        $indices = [];
        $headers = $this->data_collection[0] ?? [];

        foreach ($keys as $name) {
            $columnIndex = array_search($name, $headers, true);

            if ($columnIndex === false) {
                throw new InvalidArgumentException(sprintf('Column name "%s" was not found.', $name));
            }

            $indices[] = $columnIndex;
        }

        return $indices;
    }

    protected function shouldStructureDataCollection(): bool
    {
        if ($this->data_collection === []) {
            return false;
        }

        $firstRow = $this->data_collection[0] ?? null;

        return is_array($firstRow) && array_is_list($firstRow);
    }

    /**
     * @param array<int, mixed> $nodes
     * @return array<int, string>
     */
    protected function extractRepeatGroupKeys(array $nodes): array
    {
        $repeatGroupKeys = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $name = (string) ($node['name'] ?? '');
            if ($name === '') {
                continue;
            }

            if (($node['type'] ?? null) === 'repeat') {
                $repeatGroupKeys[] = $name;
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $repeatGroupKeys = array_merge($repeatGroupKeys, $this->extractRepeatGroupKeys($node['children']));
            }
        }

        return array_values(array_unique($repeatGroupKeys));
    }

    /**
     * @param array<int, array<int, mixed>> $dataCollection
     * @return array<int, string>
     */
    protected function extractSpreadsheetHeaders(array $dataCollection): array
    {
        $headers = $dataCollection[0] ?? [];
        if (! is_array($headers)) {
            return [];
        }

        $normalizedHeaders = [];
        foreach ($headers as $header) {
            if (! is_string($header)) {
                continue;
            }

            $header = trim($header);
            if ($header === '') {
                continue;
            }

            $normalizedHeaders[] = $header;
        }

        return $normalizedHeaders;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function validateSpreadsheetCompatibility(): array
    {
        if ($this->validators === []) {
            return [];
        }

        $expectedHeaders = $this->xform_schema !== null
            ? $this->collectCompatibleSpreadsheetFields($this->xform_schema->root()->children)
            : $this->collectExpectedHeadersFromValidators();

        $expectedHeaders = array_values(array_unique($expectedHeaders));
        $spreadsheetHeaders = array_values(array_unique($this->spreadsheet_headers));
        $missingHeaders = array_values(array_diff($expectedHeaders, $spreadsheetHeaders));

        if ($missingHeaders === []) {
            return [];
        }

        if ($this->isLikelyDifferentForm($missingHeaders, $expectedHeaders)) {
            return [[
                'index' => 0,
                'line' => 1,
                'key' => $missingHeaders[0],
                'value' => null,
                'message' => 'A planilha e o xform parecem ser de formulários diferentes. Verifique se o arquivo enviado corresponde ao formulário correto.',
            ]];
        }

        return [[
            'index' => 0,
            'line' => 1,
            'key' => $missingHeaders[0],
            'value' => null,
            'message' => sprintf(
                'A planilha não é compatível com o xform. Os campos %s são obrigatórios.',
                implode(', ', array_map(static fn (string $fieldPath): string => sprintf('"%s"', $fieldPath), $missingHeaders)),
            ),
        ]];
    }

    /**
     * @return list<string>
     */
    protected function collectExpectedHeadersFromValidators(): array
    {
        $expectedHeaders = [];

        foreach ($this->validators as $fieldPath => $validator) {
            if (! is_string($fieldPath) || $fieldPath === '') {
                continue;
            }

            $fieldType = (string) ($validator['type'] ?? 'text');
            if ($fieldType === 'group' || $fieldType === 'repeat') {
                continue;
            }

            if ($this->isIgnoredCompatibilityField($fieldPath, $fieldType)) {
                continue;
            }

            $expectedHeaders[] = $fieldPath;
        }

        return $expectedHeaders;
    }

    /**
     * @param list<XformSchemaNode> $nodes
     * @return list<string>
     */
    protected function collectCompatibleSpreadsheetFields(array $nodes): array
    {
        $expectedHeaders = [];

        foreach ($nodes as $node) {
            if (! $node instanceof XformSchemaNode) {
                continue;
            }

            if ($this->isIgnoredCompatibilitySchemaNode($node)) {
                continue;
            }

            if ($node->isGroup() || $node->isRepeat()) {
                if (! $this->hasSpreadsheetHeaderForPath($node->path)) {
                    continue;
                }

                $expectedHeaders = array_merge(
                    $expectedHeaders,
                    $this->collectCompatibleSpreadsheetFields($node->children),
                );

                continue;
            }

            if ($node->relevant !== null) {
                continue;
            }

            $expectedHeaders[] = $node->path;
        }

        return $expectedHeaders;
    }

    protected function isIgnoredCompatibilitySchemaNode(XformSchemaNode $node): bool
    {
        if (in_array($node->path, self::$ignoredCompatibilityFieldNames, true)) {
            return true;
        }

        if (in_array($node->type, self::$ignoredCompatibilityFieldTypes, true)) {
            return true;
        }

        return false;
    }

    protected function hasSpreadsheetHeaderForPath(string $path): bool
    {
        foreach ($this->spreadsheet_headers as $header) {
            if ($header === $path || str_starts_with($header, $path . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $missingHeaders
     * @param array<int, string> $expectedHeaders
     */
    protected function isLikelyDifferentForm(array $missingHeaders, array $expectedHeaders): bool
    {
        if ($expectedHeaders === []) {
            return false;
        }

        return (count($missingHeaders) / count($expectedHeaders)) >= self::COMPATIBILITY_MISMATCH_THRESHOLD;
    }

    protected function isIgnoredCompatibilityField(string $fieldPath, ?string $fieldType): bool
    {
        if (in_array($fieldPath, self::$ignoredCompatibilityFieldNames, true)) {
            return true;
        }

        if ($fieldType !== null && in_array($fieldType, self::$ignoredCompatibilityFieldTypes, true)) {
            return true;
        }

        if (in_array($fieldPath, $this->ignored_compatibility_field_paths_by_type, true)) {
            return true;
        }

        return false;
    }

    /**
     * @param array<int, string> $fieldNamesToAdd
     * @param array<int, string> $fieldNamesToRemove
     */
    public static function configureIgnoredCompatibilityFieldNames(
        array $fieldNamesToAdd = [],
        array $fieldNamesToRemove = [],
    ): void {
        self::$ignoredCompatibilityFieldNames = self::mergeCompatibilityFieldList(
            self::$ignoredCompatibilityFieldNames,
            $fieldNamesToAdd,
            $fieldNamesToRemove,
        );
    }

    /**
     * @param array<int, string> $fieldTypesToAdd
     * @param array<int, string> $fieldTypesToRemove
     */
    public static function configureIgnoredCompatibilityFieldTypes(
        array $fieldTypesToAdd = [],
        array $fieldTypesToRemove = [],
    ): void {
        self::$ignoredCompatibilityFieldTypes = self::mergeCompatibilityFieldList(
            self::$ignoredCompatibilityFieldTypes,
            $fieldTypesToAdd,
            $fieldTypesToRemove,
        );
    }

    /**
     * @param array<int, string> $currentValues
     * @param array<int, string> $valuesToAdd
     * @param array<int, string> $valuesToRemove
     * @return array<int, string>
     */
    protected static function mergeCompatibilityFieldList(
        array $currentValues,
        array $valuesToAdd,
        array $valuesToRemove,
    ): array {
        $currentValues = array_values(array_unique(array_merge($currentValues, $valuesToAdd)));

        if ($valuesToRemove === []) {
            return $currentValues;
        }

        return array_values(array_diff($currentValues, $valuesToRemove));
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @return array<int, string>
     */
    protected function collectIgnoredCompatibilityFieldPaths(array $nodes, ?string $prefix = null): array
    {
        $paths = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $name = (string) ($node['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $fieldPath = $prefix !== null && $prefix !== ''
                ? sprintf('%s/%s', $prefix, $name)
                : $name;

            $fieldType = (string) ($node['type'] ?? 'text');
            if (in_array($fieldType, self::$ignoredCompatibilityFieldTypes, true)) {
                $paths[] = $fieldPath;
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $paths = array_merge($paths, $this->collectIgnoredCompatibilityFieldPaths($node['children'], $fieldPath));
            }
        }

        return array_values(array_unique($paths));
    }

    protected function prepareDataCollection(): void
    {
        if ($this->data_collection_prepared) {
            return;
        }

        $this->structured_row_lines = [];

        if ($this->shouldStructureDataCollection()) {
            $structureSpreadsheetData = (new StructureSpreadsheetData($this->data_collection, $this->repeat_group_keys))
                ->estruture();

            $this->data_collection = $structureSpreadsheetData->toArray();
            $this->structured_row_lines = $structureSpreadsheetData->structuredRowLines();
        }

        $this->errors = [];
        $this->data_collection = $this->sanitizeCollectionValues($this->data_collection);
        $this->data_collection = $this->resolveDynamicChoices($this->data_collection);
        $this->data_collection = $this->castCollectionValues($this->data_collection);
        $this->data_collection = $this->fillMissingUuidValues($this->data_collection);
        if ($this->xform_schema !== null) {
            $this->data_collection = (new SpreadsheetStructureBuilder($this->xform_schema))->build($this->data_collection);
        }
        $this->data_collection_prepared = true;
    }

    /**
     * @param list<array<string, mixed>> $collections
     * @return list<array<string, mixed>>
     */
    protected function fillMissingUuidValues(array $collections): array
    {
        if ($this->uuid_field_paths === []) {
            return $collections;
        }

        foreach ($collections as $index => $collection) {
            if (! is_array($collection)) {
                continue;
            }

            $collections[$index] = $this->fillMissingUuidValuesInNode($collection);
        }

        return $collections;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    protected function fillMissingUuidValuesInNode(array $node): array
    {
        foreach ($this->uuid_field_paths as $uuidFieldPath) {
            $node = $this->fillMissingUuidValueAtPath($node, $uuidFieldPath);
        }

        foreach ($node as $fieldName => $fieldValue) {
            if (! is_array($fieldValue)) {
                continue;
            }

            if (array_is_list($fieldValue)) {
                foreach ($fieldValue as $childIndex => $childValue) {
                    if (! is_array($childValue)) {
                        continue;
                    }

                    $fieldValue[$childIndex] = $this->fillMissingUuidValuesInNode($childValue);
                }

                $node[$fieldName] = $fieldValue;

                continue;
            }

            $node[$fieldName] = $this->fillMissingUuidValuesInNode($fieldValue);
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    protected function fillMissingUuidValueAtPath(array $node, string $uuidFieldPath): array
    {
        if (array_key_exists($uuidFieldPath, $node)) {
            if (! $this->hasValue($node[$uuidFieldPath])) {
                $node[$uuidFieldPath] = $this->generateUuidV7();
            }

            return $node;
        }

        $fieldPrefix = $this->parentPath($uuidFieldPath);
        if ($fieldPrefix === '') {
            return $node;
        }

        if ($this->nodeHasDirectFieldPrefix($node, $fieldPrefix)) {
            $node[$uuidFieldPath] = $this->generateUuidV7();
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $node
     */
    protected function nodeHasDirectFieldPrefix(array $node, string $fieldPrefix): bool
    {
        $prefix = rtrim($fieldPrefix, '/') . '/';

        foreach ($node as $fieldName => $_fieldValue) {
            if (! is_string($fieldName)) {
                continue;
            }

            if (str_starts_with($fieldName, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected function generateUuidV7(): string
    {
        return Uuid::uuid7()->toString();
    }

    protected function sanitizeCollectionValues(array $collections): array
    {
        foreach ($collections as $index => $collection) {
            if (! is_array($collection)) {
                continue;
            }

            $collections[$index] = $this->sanitizeNodeValues($collection);
        }

        return $collections;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    protected function sanitizeNodeValues(array $node): array
    {
        foreach ($node as $fieldName => $fieldValue) {
            if (is_array($fieldValue)) {
                if (array_is_list($fieldValue)) {
                    foreach ($fieldValue as $childIndex => $childValue) {
                        if (is_array($childValue)) {
                            $fieldValue[$childIndex] = $this->sanitizeNodeValues($childValue);
                            continue;
                        }

                        $fieldValue[$childIndex] = $this->applySanitizers($childValue);
                    }

                    $node[$fieldName] = $fieldValue;
                    continue;
                }

                $node[$fieldName] = $this->sanitizeNodeValues($fieldValue);
                continue;
            }

            $node[$fieldName] = $this->applySanitizers($fieldValue);
        }

        return $node;
    }

    protected function applySanitizers(mixed $value): mixed
    {
        foreach ($this->sanitizers() as $sanitizer) {
            $value = $sanitizer($value);
        }

        return $value;
    }

    /** @return list<callable(mixed): mixed> */
    protected function sanitizers(): array
    {
        return [
            fn (mixed $value): mixed => $this->sanitizeTrim($value),
        ];
    }

    protected function sanitizeTrim(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return trim($value);
    }

    protected function castCollectionValues(array $collections): array
    {
        foreach ($collections as $index => $collection) {
            if (! is_array($collection)) {
                continue;
            }

            $collections[$index] = $this->castNodeValues($collection);
        }

        return $collections;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    protected function castNodeValues(array $node): array
    {
        foreach ($node as $fieldName => $fieldValue) {
            $fieldType = $this->resolveFieldType($fieldName);

            if (is_array($fieldValue) && array_is_list($fieldValue)) {
                foreach ($fieldValue as $childIndex => $childNode) {
                    if (! is_array($childNode)) {
                        continue;
                    }

                    $fieldValue[$childIndex] = $this->castNodeValues($childNode);
                }

                $node[$fieldName] = $fieldValue;
                continue;
            }

            if (is_array($fieldValue)) {
                $node[$fieldName] = $this->castNodeValues($fieldValue);
                continue;
            }

            $node[$fieldName] = $this->typeNormalizers()->normalize($fieldType, $fieldValue);
        }

        return $node;
    }

    protected function resolveFieldType(string $fieldName): string
    {
        if (isset($this->validators[$fieldName]['type'])) {
            return (string) $this->validators[$fieldName]['type'];
        }

        $fieldLastSegment = $this->lastSegment($fieldName);

        foreach ($this->validators as $validatorPath => $validator) {
            if (! is_string($validatorPath)) {
                continue;
            }

            if ($validatorPath === $fieldName || str_ends_with($validatorPath, '/' . $fieldName)) {
                return (string) ($validator['type'] ?? '');
            }

            if ($fieldLastSegment !== '' && $this->lastSegment($validatorPath) === $fieldLastSegment) {
                return (string) ($validator['type'] ?? '');
            }
        }

        return '';
    }

    protected function lastSegment(string $path): string
    {
        $segments = explode('/', $path);

        return (string) array_pop($segments);
    }

    protected function typeNormalizers(): TypeNormalizerRegistry
    {
        if ($this->type_normalizers === null) {
            $this->type_normalizers = TypeNormalizerRegistry::default();
        }

        return $this->type_normalizers;
    }

    protected function parentPath(string $fieldPath): string
    {
        $segments = explode('/', $fieldPath);
        array_pop($segments);

        return implode('/', $segments);
    }

    protected function hasValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_string($value) && trim($value) === '') {
            return false;
        }

        if (is_array($value) && $value === []) {
            return false;
        }

        return true;
    }

    protected function resolveDynamicChoices(array $collections): array
    {
        if ($this->dynamic_choices === []) {
            return $collections;
        }

        foreach ($collections as $index => $collection) {
            if (! is_array($collection)) {
                continue;
            }

            $dynamicChoices = $this->dynamic_choices;
            $fieldOrder = ['uc', 'estacao_amostral', 'unidade_amostral'];
            uksort($dynamicChoices, static function (string|int $left, string|int $right) use ($fieldOrder): int {
                $leftOrder = array_search($left, $fieldOrder, true);
                $rightOrder = array_search($right, $fieldOrder, true);

                return ($leftOrder === false ? count($fieldOrder) : $leftOrder)
                    <=> ($rightOrder === false ? count($fieldOrder) : $rightOrder);
            });

            foreach ($dynamicChoices as $fieldName => $options) {
                if (! array_key_exists($fieldName, $collection) || ! is_array($options)) {
                    continue;
                }

                $currentValue = $collection[$fieldName];

                if ($this->valueAlreadyResolved($currentValue, $options)) {
                    continue;
                }

                $matchedOption = $this->findDynamicChoiceByLabel(
                    $currentValue,
                    $options,
                    $fieldName,
                    $collections[$index],
                );

                if ($matchedOption === null) {
                    $sourceLine = $this->structured_row_lines[$index] ?? null;
                    $this->errors[] = [
                        'index' => $index,
                        'line' => $sourceLine ?? $this->spreadsheetLineFromIndex($index),
                        'key' => $fieldName,
                        'value' => $currentValue,
                        'message' => sprintf(
                            'O valor (%s) nao foi encontrado nas escolhas dinamicas de %s.',
                            (string) $currentValue,
                            $fieldName,
                        ),
                    ];
                    continue;
                }

                $collections[$index][$fieldName] = $matchedOption['name'];
            }
        }

        return $collections;
    }

    /** @param list<array<string, mixed>> $options */
    protected function valueAlreadyResolved(mixed $currentValue, array $options): bool
    {
        foreach ($options as $option) {
            if (! is_array($option) || ! array_key_exists('name', $option)) {
                continue;
            }

            if ($option['name'] === $currentValue) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $options
     * @return array<string, mixed>|null
     */
    protected function findDynamicChoiceByLabel(
        mixed $currentValue,
        array $options,
        string|int $fieldName,
        array $collection,
    ): ?array
    {
        $matches = [];
        foreach ($options as $option) {
            if (! is_array($option) || ! array_key_exists('label', $option)) {
                continue;
            }

            if ((string) $option['label'] === (string) $currentValue) {
                $matches[] = $option;
            }
        }

        if ($matches === []) {
            return null;
        }

        $choiceFilter = $this->choice_filters_by_field_path[(string) $fieldName] ?? null;
        if ($choiceFilter !== null && $this->choiceFilterHasChoiceColumns($choiceFilter, $options)) {
            $matches = array_values(array_filter(
                $matches,
                fn (array $option): bool => $this->matchesChoiceFilter($choiceFilter, $option, $collection),
            ));

            if ($matches === []) {
                return null;
            }

            $matchedNames = array_values(array_unique(array_map(
                static fn (array $option): string => (string) ($option['name'] ?? ''),
                $matches,
            )));

            return count($matchedNames) === 1 ? $matches[0] : null;
        }

        $parentFields = match ($fieldName) {
            'estacao_amostral' => ['uc'],
            'unidade_amostral' => ['uc', 'estacao_amostral'],
            default => [],
        };

        foreach ($parentFields as $parentField) {
            $hasRelationshipData = false;
            foreach ($matches as $option) {
                if (array_key_exists($parentField, $option)) {
                    $hasRelationshipData = true;
                    break;
                }
            }

            if (! $hasRelationshipData) {
                continue;
            }

            if (! array_key_exists($parentField, $collection)) {
                return null;
            }

            $parentValue = $collection[$parentField];
            $matches = array_values(array_filter(
                $matches,
                static fn (array $option): bool => array_key_exists($parentField, $option)
                    && (string) $option[$parentField] === (string) $parentValue,
            ));

            if ($matches === []) {
                return null;
            }
        }

        return $matches[0];
    }

    /** @param list<array<string, mixed>> $options */
    protected function choiceFilterHasChoiceColumns(string $choiceFilter, array $options): bool
    {
        $expression = preg_replace(
            '/\$\{[^}]+\}|"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/',
            '',
            $choiceFilter,
        );
        if (! is_string($expression)) {
            return false;
        }

        preg_match_all('/\b([a-zA-Z_][a-zA-Z0-9_]*)\b(?!\s*\()/', $expression, $matches);
        $columns = array_values(array_diff($matches[1] ?? [], ['and', 'or', 'div', 'mod', 'true', 'false']));
        if ($columns === []) {
            return true;
        }

        foreach ($columns as $column) {
            $isAvailable = false;
            foreach ($options as $option) {
                if (array_key_exists($column, $option)) {
                    $isAvailable = true;
                    break;
                }
            }

            if (! $isAvailable) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, mixed> $nodes
     * @return array<string, string>
     */
    protected function collectChoiceFilters(array $nodes, ?string $prefix = null): array
    {
        $choiceFilters = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $name = trim((string) ($node['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $fieldPath = $prefix !== null && $prefix !== '' ? $prefix . '/' . $name : $name;
            $choiceFilter = $node['choice_filter'] ?? null;
            if (is_string($choiceFilter) && trim($choiceFilter) !== '') {
                $choiceFilters[$fieldPath] = trim($choiceFilter);
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $choiceFilters += $this->collectChoiceFilters($node['children'], $fieldPath);
            }
        }

        return $choiceFilters;
    }

    /**
     * @param array<string, mixed> $option
     * @param array<string, mixed> $collection
     */
    protected function matchesChoiceFilter(string $choiceFilter, array $option, array $collection): bool
    {
        $expression = preg_replace_callback(
            '/\$\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            function (array $matches) use ($collection): string {
                $value = $this->findValueByName($collection, $matches[1]);

                return var_export($value, true);
            },
            $choiceFilter,
        ) ?? $choiceFilter;

        $expressionParts = preg_split(
            '/("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')/',
            $expression,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );
        if (! is_array($expressionParts)) {
            return false;
        }

        foreach ($expressionParts as $index => $part) {
            if ($index % 2 === 1) {
                continue;
            }

            $expressionParts[$index] = preg_replace_callback(
                '/\b([a-zA-Z_][a-zA-Z0-9_]*)\b(?!\s*\()/',
                static function (array $matches) use ($option): string {
                    $column = $matches[1];
                    if (! array_key_exists($column, $option)) {
                        return $column;
                    }

                    return var_export($option[$column], true);
                },
                $part,
            ) ?? $part;
        }

        try {
            return (bool) Xpath::validate(implode('', $expressionParts), null);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $collection
     */
    protected function findValueByName(array $collection, string $name): mixed
    {
        if (array_key_exists($name, $collection)) {
            return $collection[$name];
        }

        foreach ($collection as $value) {
            if (! is_array($value)) {
                continue;
            }

            $found = $this->findValueByName($value, $name);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    protected function spreadsheetLineFromIndex(int $index): int
    {
        return $index + self::SPREADSHEET_DATA_START_LINE;
    }
}
