<?php



namespace Icmbio\ValidateRegister;

use Icmbio\ValidateXpathExpression\Xpath;

class ValidateCollectionData
{
    private const INVALID_CHOICE_MESSAGE = 'O Valor (%s) nao e uma das escolhas validas: %s';
    private const INVALID_EXPRESSION_MESSAGE = 'Erro ao validar a expressao ("%s") [%s]';
    private const SPREADSHEET_DATA_START_LINE = 3;

    public function __construct() {}

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $validators
     * @param array<int, int>|null $taxons
     * @param array<string, mixed>|null $parentContext
     * @return list<array<string, mixed>>
     */
    public static function createErrorsList(
        array $data,
        array $validators,
        int $index = 0,
        ?array $parentContext = null,
        ?array $taxons = null,
        ?int $sourceLine = null,
    ): array {

        return (new self())->collectErrors($data, $validators, $index, $parentContext, $taxons, $sourceLine);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $validators
     * @param array<int, int>|null $taxons
     * @param array<string, mixed>|null $parentContext
     * @return list<array<string, mixed>>
     */
    public function collectErrors(
        array $data,
        array $validators,
        int $index,
        ?array $parentContext,
        ?array $taxons,
        ?int $sourceLine = null,
        ?string $fieldPathPrefix = null,
    ): array {
        $errors = [];
        $context = $this->buildContext($data, $parentContext);
        $sourceLine ??= $this->extractSourceLine($data) ?? $this->spreadsheetLineFromIndex($index);

        foreach ($data as $fieldKey => $fieldValue) {
            $validatorKey = array_key_exists($fieldKey, $validators)
                ? (string) $fieldKey
                : ($fieldPathPrefix !== null ? $fieldPathPrefix . '/' . $fieldKey : null);

            if ($validatorKey === null || ! array_key_exists($validatorKey, $validators)) {
                continue;
            }

            $fieldValidator = $validators[$validatorKey];
            $fieldType = (string) ($fieldValidator['type'] ?? 'text');

            if ($fieldType === 'calculate' && str_ends_with($validatorKey, 'uuid') && $this->hasValue($fieldValue)) {
                if (! $this->isValidUuid((string) $fieldValue)) {
                    $errors[] = $this->buildError($index, $validatorKey, $fieldValue, 'UUID invalido.', $sourceLine);
                }
            }

            if ($fieldType === 'integer' && $this->hasValue($fieldValue) && ! $this->isValidIntegerValue($fieldValue)) {
                $errors[] = $this->buildError($index, $validatorKey, $fieldValue, 'E esperado um valor inteiro.', $sourceLine);
            }

            if ($fieldType === 'repeat' && $this->isRepeatGroupValue($fieldValue)) {
                $errors = array_merge(
                    $errors,
                    $this->validateRepeatGroup($validatorKey, $fieldValue, $fieldValidator, $validators, $index, $context, $taxons, $sourceLine),
                );

                continue;
            }

            $errors = array_merge(
                $errors,
                $this->validateScalarField($validatorKey, $fieldValue, $fieldValidator, $context, $index, $taxons, $sourceLine),
            );
        }

        return $errors;
    }

    protected function isValidIntegerValue(mixed $fieldValue): bool
    {
        if (is_int($fieldValue)) {
            return true;
        }

        if (! is_array($fieldValue) || ! array_is_list($fieldValue)) {
            return false;
        }

        foreach ($fieldValue as $value) {
            if (! is_int($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $parentContext
     * @return array<string, mixed>
     */
    protected function buildContext(array $data, ?array $parentContext): array
    {
        $context = [];

        if ($parentContext !== null) {
            $this->flattenContextValues($parentContext, $context);
        }

        $this->flattenContextValues($data, $context);

        return $context;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     */
    protected function flattenContextValues(array $data, array &$context): void
    {
        foreach ($data as $key => $value) {
            $normalizedKey = $this->lastSegment((string) $key);

            if (is_array($value)) {
                if (array_is_list($value)) {
                    foreach ($value as $nestedValue) {
                        if (is_array($nestedValue)) {
                            $this->flattenContextValues($nestedValue, $context);
                        }
                    }

                    continue;
                }

                $context[$normalizedKey] = $value;
                $this->flattenContextValues($value, $context);

                continue;
            }

            $context[$normalizedKey] = $value;
        }
    }

    /**
     * @param mixed $fieldValue
     * @param array<string, mixed> $fieldValidator
     * @param array<string, mixed> $context
     * @param array<int, int>|null $taxons
     * @return list<array<string, mixed>>
     */
    protected function validateScalarField(
        string $fieldKey,
        mixed $fieldValue,
        array $fieldValidator,
        array $context,
        int $index,
        ?array $taxons,
        ?int $sourceLine = null,
    ): array {
        $errors = [];
        $mustValidateConstraint = true;
        $relevanceExpression = (string) ($fieldValidator['relevant'] ?? 'true()');
        $relevanceExpressionForEvaluation = $this->normalizeScopedExpression($relevanceExpression);

        try {
            $isRelevant = (bool) Xpath::validate($relevanceExpressionForEvaluation, $fieldValue, $context);
            if (! $isRelevant) {
                if ($this->hasValue($fieldValue)) {
                    $constraintExpression = (string) ($fieldValidator['constraint'] ?? 'true()');
                    $constraintExpressionForEvaluation = $this->normalizeScopedExpression($constraintExpression);

                    try {
                        $isConstraintValid = (bool) Xpath::validate($constraintExpressionForEvaluation, $fieldValue, $context);
                        $message = $isConstraintValid
                            ? sprintf(
                                'O campo "%s" não deveria ser preenchido pois não satisfaz uma condição anterior',
                                $fieldKey,
                            )
                            : (string) ($fieldValidator['constraint_message'] ?? 'Erro');

                        $errors[] = $this->buildError(
                            $index,
                            $fieldKey,
                            $fieldValue,
                            $message,
                            $sourceLine,
                        );
                    } catch (\Throwable $exception) {
                        $errors[] = $this->buildError(
                            $index,
                            $fieldKey,
                            $fieldValue,
                            sprintf(self::INVALID_EXPRESSION_MESSAGE, $constraintExpression, $exception->getMessage()),
                            $sourceLine,
                        );
                    }
                }

                return $errors;
            }
        } catch (\Throwable $exception) {
            $errors[] = $this->buildError(
                $index,
                $fieldKey,
                $fieldValue,
                sprintf(self::INVALID_EXPRESSION_MESSAGE, $relevanceExpression, $exception->getMessage()),
                $sourceLine,
            );

            return $errors;
        }

        $requiredExpression = (string) ($fieldValidator['required'] ?? 'false()');
        try {
            $isRequired = (bool) Xpath::validate($requiredExpression, $fieldValue, $context);
            if ($isRequired && $this->isEmptyRequiredValue($fieldValue)) {
                $mustValidateConstraint = false;
                $errors[] = $this->buildError(
                    $index,
                    $fieldKey,
                    $fieldValue,
                    (string) ($fieldValidator['required_message'] ?? 'Campo obrigatorio'),
                    $sourceLine,
                );
            }
        } catch (\Throwable $exception) {
            $errors[] = $this->buildError(
                $index,
                $fieldKey,
                $fieldValue,
                sprintf(self::INVALID_EXPRESSION_MESSAGE, $requiredExpression, $exception->getMessage()),
                $sourceLine,
            );
        }

        $constraintExpression = (string) ($fieldValidator['constraint'] ?? 'true()');
        $constraintExpressionForEvaluation = $this->normalizeScopedExpression($constraintExpression);
        try {
            if ($mustValidateConstraint && ! $this->isEmptyConstraintValue($fieldValue)) {
                $isValid = (bool) Xpath::validate($constraintExpressionForEvaluation, $fieldValue, $context);
                if (! $isValid) {
                    $errors[] = $this->buildError(
                        $index,
                        $fieldKey,
                        $fieldValue,
                        (string) ($fieldValidator['constraint_message'] ?? 'Erro'),
                        $sourceLine,
                    );
                }
            }
        } catch (\Throwable $exception) {
            $errors[] = $this->buildError(
                $index,
                $fieldKey,
                $fieldValue,
                sprintf(self::INVALID_EXPRESSION_MESSAGE, $constraintExpression, $exception->getMessage()),
                $sourceLine,
            );
        }

        $errors = array_merge(
            $errors,
            $this->validateTaxonList($fieldKey, $fieldValue, $index, $taxons),
        );

        $errors = array_merge(
            $errors,
            $this->validateChoices($fieldKey, $fieldValue, $fieldValidator, $index),
        );

        return $errors;
    }

    /**
     * @param mixed $fieldValue
     * @param array<string, mixed> $fieldValidator
     * @param array<string, array<string, mixed>> $validators
     * @param array<string, mixed> $context
     * @param array<int, int>|null $taxons
     * @return list<array<string, mixed>>
     */
    protected function validateRepeatGroup(
        string $fieldKey,
        mixed $fieldValue,
        array $fieldValidator,
        array $validators,
        int $index,
        array $context,
        ?array $taxons,
        ?int $sourceLine = null,
    ): array {
        $errors = [];
        $relevanceExpression = (string) ($fieldValidator['relevant'] ?? 'true()');

        try {
            $isRelevant = (bool) Xpath::validate($relevanceExpression, null, $context);
        } catch (\Throwable $exception) {
            $errors[] = $this->buildError(
                $index,
                $fieldKey,
                $fieldValue,
                sprintf(self::INVALID_EXPRESSION_MESSAGE, $relevanceExpression, $exception->getMessage()),
                $sourceLine,
            );

            return $errors;
        }

        if ($isRelevant) {
            $runningIndex = $index;
            foreach ((array) $fieldValue as $childNode) {
                $runningIndex++;
                if (! is_array($childNode)) {
                    continue;
                }
                $errors = array_merge(
                    $errors,
                    $this->collectErrors($childNode, $validators, $runningIndex, $context, $taxons, $sourceLine, $fieldKey),
                );
            }

            return $errors;
        }

        if ($this->repeatGroupHasValues($fieldValue)) {
            $errors[] = $this->buildError(
                $index,
                $fieldKey,
                '',
                sprintf(
                    'Nao e permitido entrar com valores para este grupo, pois nao atendeu o criterio %s',
                    $relevanceExpression,
                ),
                $sourceLine,
            );
        }

        return $errors;
    }

    /**
     * @param mixed $fieldValue
     */
    protected function repeatGroupHasValues(mixed $fieldValue): bool
    {
        if (! is_array($fieldValue) || ! array_is_list($fieldValue)) {
            return false;
        }

        foreach ($fieldValue as $childNode) {
            if (! is_array($childNode)) {
                if ($this->hasValue($childNode)) {
                    return true;
                }

                continue;
            }

            foreach ($childNode as $childValue) {
                if (is_array($childValue)) {
                    if ($this->repeatGroupHasValues($childValue)) {
                        return true;
                    }

                    continue;
                }

                if ($this->hasValue($childValue)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param mixed $fieldValue
     * @param array<int, int>|null $taxons
     * @return list<array<string, mixed>>
     */
    protected function validateTaxonList(string $fieldKey, mixed $fieldValue, int $index, ?array $taxons): array
    {
        $errors = [];
        if (! str_ends_with($fieldKey, 'taxon_lista') || ! $this->hasValue($fieldValue)) {
            return $errors;
        }

        $taxonValueAsString = (string) $fieldValue;
        if (! ctype_digit($taxonValueAsString)) {
            $errors[] = $this->buildError($index, $fieldKey, $fieldValue, 'O valor taxon_lista deve ser um numero.');

            return $errors;
        }

        $taxonValue = (int) $taxonValueAsString;
        if ($taxons !== null && ! in_array($taxonValue, $taxons, true)) {
            $errors[] = $this->buildError(
                $index,
                $fieldKey,
                $taxonValue,
                sprintf(self::INVALID_CHOICE_MESSAGE, (string) $taxonValue, implode(', ', $taxons)),
            );
        }

        return $errors;
    }

    /**
     * @param mixed $fieldValue
     * @param array<string, mixed> $fieldValidator
     * @return list<array<string, mixed>>
     */
    protected function validateChoices(string $fieldKey, mixed $fieldValue, array $fieldValidator, int $index): array
    {
        $errors = [];
        $choices = $fieldValidator['choices'] ?? null;
        if (! is_array($choices)) {
            return $errors;
        }

        if (
            str_ends_with($fieldKey, 'uc')
            || str_ends_with($fieldKey, 'estacao_amostral')
            || str_ends_with($fieldKey, 'unidade_amostral')
            || str_ends_with($fieldKey, 'taxon_lista')
        ) {
            return $errors;
        }

        $choiceListAsString = implode(', ', array_map('strval', $choices));
        $fieldType = (string) ($fieldValidator['type'] ?? 'text');

        if ($fieldType === 'select one') {
            if ($this->hasValue($fieldValue) && ! in_array((string) $fieldValue, array_map('strval', $choices), true)) {
                $errors[] = $this->buildError(
                    $index,
                    $fieldKey,
                    $fieldValue,
                    sprintf(self::INVALID_CHOICE_MESSAGE, (string) $fieldValue, $choiceListAsString),
                );
            }

            return $errors;
        }

        if ($fieldType === 'select all that apply') {
            $values = explode(' ', (string) $fieldValue);
            $stringChoices = array_map('strval', $choices);
            foreach ($values as $singleValue) {
                if ($singleValue !== '' && ! in_array($singleValue, $stringChoices, true)) {
                    $errors[] = $this->buildError(
                        $index,
                        $fieldKey,
                        $fieldValue,
                        sprintf(self::INVALID_CHOICE_MESSAGE, $singleValue, $choiceListAsString),
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return array{index: int, line: int, key: string, value: mixed, message: string}
     */
    protected function buildError(
        int $index,
        string $fieldKey,
        mixed $fieldValue,
        string $message,
        ?int $sourceLine = null,
    ): array
    {
        return [
            'index' => $index,
            'line' => $sourceLine ?? $this->spreadsheetLineFromIndex($index),
            'key' => $fieldKey,
            'value' => $fieldValue,
            'message' => $message,
        ];
    }

    protected function normalizeScopedExpression(string $expression): string
    {
        return preg_replace_callback(
            '/\.\.\/([a-zA-Z_][a-zA-Z0-9_]*)/',
            static fn (array $matches): string => '${' . $matches[1] . '}',
            $expression,
        ) ?? $expression;
    }

    protected function spreadsheetLineFromIndex(int $index): int
    {
        return $index + self::SPREADSHEET_DATA_START_LINE;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function extractSourceLine(array $data): ?int
    {
        $sourceLine = $data['__line'] ?? null;

        return is_int($sourceLine) && $sourceLine > 0 ? $sourceLine : null;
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

    protected function isEmptyRequiredValue(mixed $value): bool
    {
        if ($value === 0 || $value === '0') {
            return false;
        }

        return ! $this->hasValue($value);
    }

    protected function isEmptyConstraintValue(mixed $value): bool
    {
        if ($value === '' || $value === null) {
            return true;
        }

        if (is_float($value) && is_nan($value)) {
            return true;
        }

        return false;
    }

    protected function isRepeatGroupValue(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    protected function lastSegment(string $fieldKey): string
    {
        $segments = explode('/', $fieldKey);

        return (string) end($segments);
    }

    protected function isValidUuid(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value,
        );
    }
}
