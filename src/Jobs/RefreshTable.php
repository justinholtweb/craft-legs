<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Jobs;

use CraftCms\Cms\Queue\Job;
use Illuminate\Support\Facades\Cache;
use JustinHoltWeb\Legs\Services\QuerySource;
use JustinHoltWeb\Legs\Services\Tables;
use Override;

use function CraftCms\Cms\t;

/**
 * Rebuilds one query-backed table.
 *
 * Idempotent and cheap to lose: if the job never runs, the table keeps serving its last good grid
 * rather than an empty one, and the next save schedules another.
 */
class RefreshTable extends Job
{
    public function __construct(public int $tableId)
    {
        parent::__construct();
    }

    public function handle(Tables $tables, QuerySource $querySource): void
    {
        Cache::forget("legs:refresh:{$this->tableId}");

        $table = $tables->getTableById($this->tableId);

        if ($table) {
            $querySource->refresh($table);
        }
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return t('Refreshing a Legs table', category: 'legs');
    }
}
