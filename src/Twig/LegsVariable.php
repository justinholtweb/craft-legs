<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Twig;

use CraftCms\Cms\Support\Url;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\Legs\Elements\Queries\TableQuery;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Models\InlineTable;
use JustinHoltWeb\Legs\Plugin;
use JustinHoltWeb\Legs\Services\Exporter;
use JustinHoltWeb\Legs\Services\Tables;

/**
 * The template API: `craft.legs` and the `legs` global in Twig, `$legs` in Blade.
 *
 * Every way of putting a table on a page lands here, so Twig and Blade cannot drift.
 */
class LegsVariable
{
    /** `craft.legs.table('prices')` — by handle or by id. */
    public function table(string|int|null $handle): ?Table
    {
        if ($handle === null || $handle === '') {
            return null;
        }

        $tables = app(Tables::class);

        return is_numeric($handle)
            ? $tables->getTableById((int) $handle)
            : $tables->getTableByHandle((string) $handle);
    }

    /**
     * `{{ craft.legs.render('prices') }}` — the short way to put a table on a page.
     *
     * Takes a handle, an id, a table, or an inline field value. Returns an empty string rather
     * than throwing when the handle is wrong: a missing table should cost you a table, not the
     * page.
     *
     * @param  array<string, mixed>  $options
     */
    public function render(mixed $table, array $options = []): HtmlString
    {
        if ($table instanceof Table || $table instanceof InlineTable) {
            return $table->render($options);
        }

        if (is_string($table) || is_int($table)) {
            $found = $this->table($table);

            if ($found) {
                return $found->render($options);
            }
        }

        return new HtmlString('');
    }

    /**
     * `craft.legs.tables()` — a normal element query, for listing or filtering.
     *
     * Only one spelling on purpose: a `tables()` method beside a `getTables()` getter is a trap
     * in Twig, which resolves the bare method first.
     *
     * @param  array<string, mixed>  $criteria
     */
    public function tables(array $criteria = []): TableQuery
    {
        $query = Table::find();

        foreach ($criteria as $param => $value) {
            $query->$param($value);
        }

        return $query;
    }

    /** The tag to paste into a rich-text field. */
    public function embedCode(string|int|null $handle): string
    {
        return $this->table($handle)?->getEmbedCode() ?? '';
    }

    // Export
    // -------------------------------------------------------------------------
    //
    // The serialisers, straight: a template that asks for a table's CSV has already decided the
    // visitor may have it, so these are not gated on `downloadable` the way the route is. They
    // return a string, not a download — link to exportUrl() and let Legs send the file.

    /** `{{ craft.legs.csv('prices') }}` — the grid as CSV, or an empty string. */
    public function csv(string|int|null $handle, string $delimiter = ','): string
    {
        $table = $this->table($handle);

        return $table ? app(Exporter::class)->toCsv($table->getData(), $delimiter) : '';
    }

    /** The round-trip format: options, merges and column settings as well as the cells. */
    public function json(string|int|null $handle): string
    {
        $table = $this->table($handle);

        return $table ? app(Exporter::class)->toJson($table) : '';
    }

    /** The rendered table as a standalone HTML string. */
    public function html(string|int|null $handle): string
    {
        $table = $this->table($handle);

        return $table ? app(Exporter::class)->toHtml($table) : '';
    }

    /**
     * `{{ craft.legs.exportUrl('prices', 'csv') }}` — the download link for a table.
     *
     * Returns null rather than a dead link when the table is missing, when its author has not
     * ticked `downloadable`, or when the site has turned the route off, so a template can write
     * `{% if url %}` and get a button that only appears when it would work.
     */
    public function exportUrl(string|int|null $handle, string $format = 'csv'): ?string
    {
        $table = $this->table($handle);

        if (! $table || ! $table->getIsDownloadable()) {
            return null;
        }

        $path = Plugin::getInstance()->getSettings()->normalizedExportPath();

        if ($path === null) {
            return null;
        }

        return Url::siteUrl(sprintf('%s/%s/%s', $path, $table->handle, $format));
    }
}
