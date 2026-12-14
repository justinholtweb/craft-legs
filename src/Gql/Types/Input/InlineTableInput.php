<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Gql\Types\Input;

use CraftCms\Cms\Gql\GqlEntityRegistry;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;
use JustinHoltWeb\Legs\Mcp\Schemas;
use JustinHoltWeb\Legs\Models\TableData;

/**
 * What a Legs field in inline mode accepts from a GraphQL mutation — and, because Craft's MCP
 * server builds a field's JSON schema from its mutation input type, from an agent's
 * `elements_create` / `elements_update` too.
 *
 * Shaped exactly like the field's serialized value (`{data, options, caption}`, with `data` the
 * grid document {@see TableData} reads), so a value read through
 * `elements_get` can be edited and sent straight back.
 */
class InlineTableInput
{
    public const NAME = 'LegsInlineTableInput';

    public static function getType(): Type
    {
        return GqlEntityRegistry::getOrCreate(self::NAME, fn () => new InputObjectType([
            'name' => self::NAME,
            'description' => 'A table that belongs to the element it is on. The whole value is replaced: data is the grid, options and caption its presentation.',
            'fields' => fn () => [
                'data' => [
                    'type' => self::gridType(),
                    'description' => 'The grid.',
                ],
                'options' => [
                    'type' => self::optionsType(),
                    'description' => 'Omitted keys take the field’s defaults.',
                    'inputSchema' => Schemas::OPTIONS,
                ],
                'caption' => [
                    'type' => Type::string(),
                    'description' => 'The table’s <caption>.',
                ],
            ],
            'normalizeValue' => [self::class, 'normalizeValue'],
        ]));
    }

    /**
     * Leaves the value in the array shape the field's `normalizeValue()` reads, minus the nulls a
     * GraphQL client sends for fields it left out.
     */
    public static function normalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        return array_filter($value, static fn ($item) => $item !== null);
    }

    public static function gridType(): Type
    {
        return GqlEntityRegistry::getOrCreate('LegsGridInput', fn () => new InputObjectType([
            'name' => 'LegsGridInput',
            'description' => 'A Legs grid: cells row by row, with how many leading rows are headers and trailing rows footers.',
            'fields' => fn () => [
                'cells' => [
                    'type' => Type::nonNull(Type::listOf(Type::nonNull(Type::listOf(Type::string())))),
                    'description' => 'Rows of cell strings, header rows first.',
                    'inputSchema' => Schemas::CELLS,
                ],
                'headerRows' => [
                    'type' => Type::int(),
                    'description' => 'How many leading rows are header rows. Default 1.',
                ],
                'footerRows' => [
                    'type' => Type::int(),
                    'description' => 'How many trailing rows are footer rows. Default 0.',
                ],
                // `inputSchema` is what Craft's MCP server shows agents in place of the schema it
                // would infer: the same one Legs' own tools use, which lets an empty `{}` through.
                'columns' => [
                    'type' => Type::listOf(self::columnType()),
                    'inputSchema' => Schemas::COLUMNS,
                ],
                'rows' => [
                    'type' => Type::listOf(self::rowType()),
                    'inputSchema' => Schemas::ROWS,
                ],
                'merges' => [
                    'type' => Type::listOf(self::mergeType()),
                    'inputSchema' => Schemas::MERGES,
                ],
            ],
        ]));
    }

    public static function columnType(): Type
    {
        return GqlEntityRegistry::getOrCreate('LegsColumnInput', fn () => new InputObjectType([
            'name' => 'LegsColumnInput',
            'fields' => fn () => [
                'align' => ['type' => self::enum('LegsAlign', ['left', 'center', 'right'])],
                'width' => ['type' => Type::string(), 'description' => 'A CSS width, e.g. 8rem or 20%.'],
                'sortAs' => ['type' => self::enum('LegsSortAs', ['auto', 'text', 'number', 'date']), 'description' => 'How the column sorts. auto sniffs the values.'],
                'sortable' => ['type' => Type::boolean()],
                'hidden' => ['type' => Type::boolean()],
                'metadata' => ['type' => Type::boolean(), 'description' => 'With hidden: still render it, visually hidden, for front-end search.'],
                'class' => ['type' => Type::string()],
            ],
        ]));
    }

    public static function rowType(): Type
    {
        return GqlEntityRegistry::getOrCreate('LegsRowInput', fn () => new InputObjectType([
            'name' => 'LegsRowInput',
            'fields' => fn () => [
                'hidden' => ['type' => Type::boolean()],
                'class' => ['type' => Type::string()],
            ],
        ]));
    }

    public static function mergeType(): Type
    {
        return GqlEntityRegistry::getOrCreate('LegsMergeInput', fn () => new InputObjectType([
            'name' => 'LegsMergeInput',
            'fields' => fn () => [
                'row' => ['type' => Type::nonNull(Type::int())],
                'col' => ['type' => Type::nonNull(Type::int())],
                'rowspan' => ['type' => Type::int()],
                'colspan' => ['type' => Type::int()],
            ],
        ]));
    }

    public static function optionsType(): Type
    {
        return GqlEntityRegistry::getOrCreate('LegsTableOptionsInput', fn () => new InputObjectType([
            'name' => 'LegsTableOptionsInput',
            'fields' => fn () => [
                'sortable' => ['type' => Type::boolean()],
                'defaultSortColumn' => ['type' => Type::int(), 'description' => 'Zero-based column the table starts sorted by.'],
                'defaultSortDir' => ['type' => self::enum('LegsSortDir', ['asc', 'desc'])],
                'searchable' => ['type' => Type::boolean()],
                'paginate' => ['type' => Type::boolean()],
                'perPage' => ['type' => Type::int()],
                'responsive' => ['type' => self::enum('LegsResponsive', ['none', 'scroll', 'stack'])],
                'striped' => ['type' => Type::boolean()],
                'hover' => ['type' => Type::boolean()],
                'bordered' => ['type' => Type::boolean()],
                'compact' => ['type' => Type::boolean()],
                'stickyHeader' => ['type' => Type::boolean()],
                'captionPosition' => ['type' => self::enum('LegsCaptionPosition', ['top', 'bottom'])],
                'formulas' => ['type' => Type::boolean()],
                'class' => ['type' => Type::string()],
                'downloadable' => ['type' => Type::boolean()],
            ],
        ]));
    }

    /**
     * @param  list<string>  $values
     */
    private static function enum(string $name, array $values): Type
    {
        return GqlEntityRegistry::getOrCreate($name, fn () => new EnumType([
            'name' => $name,
            'values' => array_combine($values, array_map(static fn (string $value) => ['value' => $value], $values)),
        ]));
    }
}
