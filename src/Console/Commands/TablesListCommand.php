<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Legs\Services\Tables;
use Override;

/**
 * Lists every table in the library — `php artisan legs:tables:list` (Legs 5: `legs/tables`).
 */
class TablesListCommand extends Command
{
    use CraftCommand;

    #[Override]
    protected $signature = 'legs:tables:list';

    #[Override]
    protected $description = 'Lists every table in the Legs library.';

    #[Override]
    protected $aliases = ['legs/tables', 'legs/tables/index'];

    public function handle(Tables $tables): int
    {
        $all = $tables->getAllTables();

        if ($all === []) {
            $this->line('No tables yet.');

            return self::SUCCESS;
        }

        $this->table(['Handle', 'Size', 'Built from', 'Name'], array_map(static fn ($table) => [
            $table->handle,
            sprintf('%d × %d', $table->getData()->getRowCount(), $table->getData()->getColCount()),
            $table->source,
            $table->title,
        ], $all));

        $this->line(sprintf('%d %s', count($all), count($all) === 1 ? 'table' : 'tables'));

        return self::SUCCESS;
    }
}
