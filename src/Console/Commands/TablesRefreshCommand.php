<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Plugin;
use JustinHoltWeb\Legs\Services\QuerySource;
use Override;
use Throwable;

/**
 * Rebuilds query-backed tables from their queries — `php artisan legs:tables:refresh`.
 *
 * The one that matters operationally: a site that would rather rebuild its query tables on a
 * schedule than on every element save can turn `refreshOnElementSave` off and run this from the
 * scheduler or cron.
 */
class TablesRefreshCommand extends Command
{
    use CraftCommand;

    #[Override]
    protected $signature = 'legs:tables:refresh
        {--handle= : Only refresh this table}';

    #[Override]
    protected $description = 'Rebuilds Legs tables that are built from an element query.';

    #[Override]
    protected $aliases = ['legs/tables/refresh'];

    public function handle(QuerySource $querySource): int
    {
        if (! Plugin::getInstance()->isPro()) {
            $this->error('Tables built from an element query are a Pro feature.');

            return self::FAILURE;
        }

        $query = Table::find()->source(Table::SOURCE_QUERY)->status(null);
        $handle = $this->option('handle');

        if (is_string($handle) && $handle !== '') {
            $query->handle($handle);
        }

        /** @var list<Table> $tables */
        $tables = $query->all();

        if ($tables === []) {
            $this->line('Nothing to refresh.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($tables as $table) {
            try {
                if ($querySource->refresh($table)) {
                    $this->info(sprintf('%s: %d rows', $table->handle, $table->getData()->getRowCount()));
                } else {
                    $failed++;
                    $this->error("{$table->handle}: failed");
                }
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$table->handle}: failed: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
