<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Elements\Validation;

use Closure;
use CraftCms\Cms\Element\Validation\ElementRules;
use Illuminate\Validation\Rule;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Services\Tables;
use Override;

use function CraftCms\Cms\t;

/**
 * Validation for tables, for every save path: the table screen, MCP, the console, imports.
 *
 * @extends ElementRules<Table>
 *
 * @property Table $subject
 */
class TableRules extends ElementRules
{
    /** @return array<string, mixed> */
    #[Override]
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // Dashes are allowed on purpose: `{legs:price-list:render}` parses fine — Craft's ref
            // pattern is far looser than its handle pattern — and reads better than `priceList`.
            'handle' => ['required', 'string', 'max:255', 'regex:'.Table::HANDLE_PATTERN, $this->handleIsFree(...)],
            'caption' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'source' => ['required', Rule::in(Table::SOURCES)],
            'translationMethod' => ['required', Rule::in(Table::TRANSLATION_METHODS)],
            'rowCount' => ['integer'],
            'colCount' => ['integer'],
        ];
    }

    /** @return array<string, string> */
    #[Override]
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'handle.regex' => t('Handles must start with a letter and contain only letters, numbers, dashes and underscores.', category: 'legs'),
        ];
    }

    /**
     * Handles have to be unique among *live* tables, not among rows.
     *
     * A unique rule over `legs_tables` would be the obvious rule and is the wrong one: a deleted
     * table keeps its row until garbage collection, so its handle would stay taken forever, and an
     * author would be told "already taken" by a table they cannot see anywhere. Element queries
     * exclude trashed elements, so asking one is the same question an author is asking.
     */
    private function handleIsFree(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (app(Tables::class)->handleIsTaken($value, $this->subject->id)) {
            $fail(t('Another table is already using the handle “{handle}”.', ['handle' => $value], category: 'legs'));
        }
    }
}
