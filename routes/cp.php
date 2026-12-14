<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Legs\Http\Controllers\EmbedsController;
use JustinHoltWeb\Legs\Http\Controllers\TablesController;
use JustinHoltWeb\Legs\Plugin;

use function CraftCms\Cms\cp_url;

// The CP group already applies `web`, `auth`, `can:accessCp` and the cpTrigger prefix. Every route
// also needs Legs' view permission, as every Legs 5 controller required; writes check their own
// permission in the controller.

Route::middleware('can:'.Plugin::PERMISSION_VIEW)->group(function () {
    // Route::redirect() would drop the cpTrigger prefix, so redirect through cp_url().
    Route::get('legs', fn () => redirect(cp_url('legs/tables')))->name('legs');

    Route::get('legs/tables', [TablesController::class, 'index'])->name('legs.tables');
    Route::get('legs/tables/new', [TablesController::class, 'create'])->name('legs.tables.create');
    Route::post('legs/tables', [TablesController::class, 'save'])->name('legs.tables.save');
    Route::post('legs/tables/ui', [TablesController::class, 'refresh'])->name('legs.tables.ui');
    Route::get('legs/tables/{tableId}', [TablesController::class, 'edit'])->whereNumber('tableId')->name('legs.tables.edit');
    Route::delete('legs/tables/{tableId}', [TablesController::class, 'destroy'])->whereNumber('tableId')->name('legs.tables.destroy');
    Route::post('legs/tables/{tableId}/duplicate', [TablesController::class, 'duplicate'])->whereNumber('tableId')->name('legs.tables.duplicate');
    Route::post('legs/tables/{tableId}/refresh', [TablesController::class, 'rebuild'])->whereNumber('tableId')->name('legs.tables.refresh');
    Route::get('legs/tables/{tableId}/import', [TablesController::class, 'importScreen'])->whereNumber('tableId')->name('legs.tables.import');
    Route::post('legs/tables/{tableId}/import', [TablesController::class, 'import'])->whereNumber('tableId')->name('legs.tables.import.save');
    Route::get('legs/tables/{tableId}/export/{format}', [TablesController::class, 'export'])
        ->whereNumber('tableId')
        ->whereIn('format', ['csv', 'json', 'html', 'xlsx'])
        ->name('legs.tables.export');

    Route::get('legs/embeds/tables', EmbedsController::class)->name('legs.embeds');
});
