<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Legs\Services\Exporter;
use JustinHoltWeb\Legs\Services\Tables;
use Override;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints a table in a portable format — `php artisan legs:tables:export prices --format=json`.
 */
class TablesExportCommand extends Command
{
    use CraftCommand;

    #[Override]
    protected $signature = 'legs:tables:export
        {handle : The table to export}
        {--format=csv : csv, json or html}';

    #[Override]
    protected $description = 'Prints a Legs table as CSV, JSON or HTML.';

    #[Override]
    protected $aliases = ['legs/tables/export'];

    public function handle(Tables $tables, Exporter $exporter): int
    {
        $handle = (string) $this->argument('handle');
        $table = $tables->getTableByHandle($handle);

        if (! $table) {
            $this->error("No table with the handle “{$handle}”.");

            return self::FAILURE;
        }

        $this->output->write(match ($this->option('format')) {
            'json' => $exporter->toJson($table),
            'html' => $exporter->toHtml($table),
            default => $exporter->toCsv($table->getData()),
        }, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
