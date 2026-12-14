<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Mcp;

/**
 * JSON schemas for a table's parts, shared by Legs' MCP tools and by the Legs field's GraphQL
 * input type — which Craft's MCP server turns into the field's schema for `elements_create` and
 * `elements_update` — so an agent is told the same thing about a grid either way.
 *
 * No Craft MCP classes in here: the field's input type loads on every Craft version Legs supports.
 *
 * Object schemas that may legitimately be empty also accept an empty array (`maxItems: 0`). The MCP
 * SDK converts arguments to PHP arrays before validating them, and `{}` becomes `[]` — so a plain
 * `{}` for a column with default options would otherwise fail its own schema.
 */
class Schemas
{
    public const array CELLS = [
        'type' => 'array',
        'description' => 'The grid, row by row: each row a list of cell strings. Header rows come first and footer rows last (see headerRows and footerRows). Cells may hold inline HTML such as a link or <strong>; it is sanitized when the table renders. Ragged rows are padded with empty cells. A cell starting with = is a formula (=SUM(B2:B9)) when the table’s formulas option is on.',
        'items' => ['type' => 'array', 'items' => ['type' => ['string', 'number', 'null']], 'maxItems' => 200],
        'minItems' => 1,
        'maxItems' => 5000,
    ];

    public const array COLUMNS = [
        'type' => 'array',
        'description' => 'Per-column options, one object per column, left to right. Omitted keys keep their defaults.',
        'items' => [
            // An empty array is an empty object: the SDK decodes `{}` to `[]` before validating.
            'type' => ['object', 'array'],
            'maxItems' => 0,
            'description' => 'One column’s options. {} keeps the defaults.',
            'properties' => [
                'align' => ['type' => 'string', 'enum' => ['left', 'center', 'right']],
                'width' => ['type' => ['string', 'null'], 'description' => 'A CSS width, e.g. 8rem or 20%.'],
                'sortAs' => ['type' => 'string', 'enum' => ['auto', 'text', 'number', 'date'], 'description' => 'How the column sorts. auto sniffs the values.'],
                'sortable' => ['type' => 'boolean'],
                'hidden' => ['type' => 'boolean', 'description' => 'Leave the column out of the rendered table.'],
                'metadata' => ['type' => 'boolean', 'description' => 'With hidden: still render it, visually hidden, so front-end search can match its values.'],
                'class' => ['type' => ['string', 'null']],
            ],
            'additionalProperties' => false,
        ],
        'maxItems' => 200,
    ];

    public const array ROWS = [
        'type' => 'array',
        'description' => 'Per-row options, one object per row, top to bottom.',
        'items' => [
            'type' => ['object', 'array'],
            'maxItems' => 0,
            'description' => 'One row’s options. {} keeps the defaults.',
            'properties' => [
                'hidden' => ['type' => 'boolean'],
                'class' => ['type' => ['string', 'null']],
            ],
            'additionalProperties' => false,
        ],
        'maxItems' => 5000,
    ];

    public const array MERGES = [
        'type' => 'array',
        'description' => 'Merged regions (Pro), each anchored at its top-left cell, zero-based. Merges that no longer fit the grid are dropped.',
        'items' => [
            'type' => 'object',
            'properties' => [
                'row' => ['type' => 'integer', 'minimum' => 0],
                'col' => ['type' => 'integer', 'minimum' => 0],
                'rowspan' => ['type' => 'integer', 'minimum' => 1],
                'colspan' => ['type' => 'integer', 'minimum' => 1],
            ],
            'required' => ['row', 'col'],
            'additionalProperties' => false,
        ],
    ];

    public const array OPTIONS = [
        'type' => ['object', 'array'],
        'maxItems' => 0,
        'description' => 'Presentation options. searchable, paginate, formulas and responsive=stack are Pro: on Lite they are switched off.',
        'properties' => [
            'sortable' => ['type' => 'boolean', 'description' => 'Visitors sort by clicking a column heading.'],
            'defaultSortColumn' => ['type' => ['integer', 'null'], 'minimum' => 0, 'description' => 'Zero-based column the table starts sorted by, or null for the entered order.'],
            'defaultSortDir' => ['type' => 'string', 'enum' => ['asc', 'desc']],
            'searchable' => ['type' => 'boolean'],
            'paginate' => ['type' => 'boolean'],
            'perPage' => ['type' => 'integer', 'minimum' => 1],
            'responsive' => ['type' => 'string', 'enum' => ['none', 'scroll', 'stack']],
            'striped' => ['type' => 'boolean'],
            'hover' => ['type' => 'boolean'],
            'bordered' => ['type' => 'boolean'],
            'compact' => ['type' => 'boolean'],
            'stickyHeader' => ['type' => 'boolean'],
            'captionPosition' => ['type' => 'string', 'enum' => ['top', 'bottom']],
            'formulas' => ['type' => 'boolean', 'description' => 'Evaluate =SUM(…) style cells when the table renders.'],
            'class' => ['type' => ['string', 'null'], 'description' => 'Extra classes on the wrapper.'],
            'downloadable' => ['type' => 'boolean', 'description' => 'Let visitors download the table from the front-end export route.'],
        ],
        'additionalProperties' => false,
    ];

    public const array QUERY = [
        'type' => 'object',
        'description' => 'Build the table from an element query (Pro). The grid is rebuilt from the query on save and whenever a matching element changes, replacing anything typed into it. Non-admins may only query entries, assets and Commerce products/variants, with attribute and custom-field columns, and without a status criterion.',
        'properties' => [
            'elementType' => ['type' => 'string', 'description' => 'Element class, e.g. CraftCms\\Cms\\Entry\\Elements\\Entry. Craft 5 names (craft\\elements\\Entry) are accepted too.'],
            'criteria' => ['type' => ['object', 'array'], 'maxItems' => 0, 'description' => 'Element query params, e.g. {"section": "products", "orderBy": "title asc", "limit": 200}. limit is capped at 5000 (default 500).'],
            'columns' => [
                'type' => 'array',
                'minItems' => 1,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string', 'description' => 'The column heading.'],
                        'type' => ['type' => 'string', 'enum' => ['attribute', 'field', 'template'], 'description' => 'template (admins only) is an object template such as {title|upper}.'],
                        'value' => ['type' => 'string', 'description' => 'The attribute name, field handle or template.'],
                    ],
                    'required' => ['value'],
                    'additionalProperties' => false,
                ],
            ],
            'includeHeader' => ['type' => 'boolean', 'description' => 'Put the column labels in a header row. Default true.'],
        ],
        'required' => ['columns'],
        'additionalProperties' => false,
    ];
}
