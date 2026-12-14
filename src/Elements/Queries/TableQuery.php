<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Elements\Queries;

use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use Illuminate\Database\Query\JoinClause;
use JustinHoltWeb\Legs\Elements\Table;
use Override;

/**
 * Element query for tables.
 *
 * `legs_tables` is the element's own table (what a table *is*); `legs_table_content` is joined per
 * site (what it *says*). The `ref` param is what makes `{legs:my-prices:render}` work: Craft's
 * `parseRefs()` calls `->ref()` when the query has one, then indexes the results on
 * `$element->getRef()`, so this and `Table::getRef()` have to name the same column.
 *
 * @extends ElementQuery<Table>
 */
class TableQuery extends ElementQuery
{
    #[Override]
    protected string $table = 'legs_tables';

    #[Override]
    protected array $defaultOrderBy = [
        'elements_sites.title' => SORT_ASC,
        'elements.id' => SORT_ASC,
    ];

    public mixed $handle = null;

    public mixed $source = null;

    public mixed $ref = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        parent::__construct(Table::class, $config);

        // The per-site half, on the site row the query is already reading.
        $this->query->leftJoin('legs_table_content as legs_content', function (JoinClause $join) {
            $join->on('legs_content.id', '=', 'elements.id')
                ->on('legs_content.siteId', '=', 'elements_sites.siteId');
        });

        $this->query->addSelect([
            'legs_tables.handle as handle',
            'legs_tables.options as options',
            'legs_tables.source as source',
            'legs_tables.sourceConfig as sourceConfig',
            'legs_tables.translationMethod as translationMethod',
            'legs_tables.rowCount as rowCount',
            'legs_tables.colCount as colCount',
            'legs_content.caption as caption',
            'legs_content.description as description',
            'legs_content.data as data',
            'legs_content.lastRefreshedAt as lastRefreshedAt',
        ]);

        $this->beforeQuery(static function (self $query) {
            if ($query->handle !== null) {
                $query->whereParam('legs_tables.handle', $query->handle);
            }

            if ($query->source !== null) {
                $query->whereParam('legs_tables.source', $query->source);
            }

            if ($query->ref !== null) {
                $query->whereParam('legs_tables.handle', $query->ref);
            }
        });
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the results to tables with the given handle(s).')]
    public function handle(mixed $value): static
    {
        $this->handle = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the results to tables built a given way: `manual`, `import` or `query`.')]
    public function source(mixed $value): static
    {
        $this->source = $value;

        return $this;
    }

    /**
     * Narrows the results by reference — a table's handle. Craft's ref-tag parser calls this.
     */
    public function ref(mixed $value): static
    {
        $this->ref = $value;

        return $this;
    }
}
