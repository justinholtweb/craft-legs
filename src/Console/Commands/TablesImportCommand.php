<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Services\Importer;
use JustinHoltWeb\Legs\Services\Tables;
use Override;
use Throwable;

/**
 * Replaces a table's grid from a file — `php artisan legs:tables:import prices ./prices.csv`.
 */
class TablesImportCommand extends Command
{
    use CraftCommand;

    #[Override]
    protected $signature = 'legs:tables:import
        {handle : The table to overwrite}
        {path : The file to read: CSV, TSV, JSON, HTML or (Pro) a spreadsheet}
        {--header-rows=1 : How many leading rows are header rows}';

    #[Override]
    protected $description = 'Replaces a Legs table’s grid from a file.';

    #[Override]
    protected $aliases = ['legs/tables/import'];

    public function handle(Tables $tables, Importer $importer): int
    {
        $handle = (string) $this->argument('handle');
        $path = (string) $this->argument('path');
        $table = $tables->getTableByHandle($handle);

        if (! $table) {
            $this->error("No table with the handle “{$handle}”.");

            return self::FAILURE;
        }

        if (! is_file($path)) {
            $this->error("No file at {$path}.");

            return self::FAILURE;
        }

        try {
            $data = $importer->fromFile($path, basename($path), max(0, (int) $this->option('header-rows')));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $table->setData($data);
        $table->source = Table::SOURCE_IMPORT;

        if (! $tables->saveTable($table)) {
            $this->error(implode("\n", $table->errors()->all()));

            return self::FAILURE;
        }

        $this->info(sprintf('Imported %d rows into %s.', $data->getRowCount(), $handle));

        return self::SUCCESS;
    }
}
