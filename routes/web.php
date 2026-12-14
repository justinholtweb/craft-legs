<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Legs\Http\Controllers\DownloadController;
use JustinHoltWeb\Legs\Plugin;

/*
 * The front-end download route: `legs/export/<handle>/<format>` unless the site moved it.
 *
 * Registered for everyone, because the gate is the table's own `downloadable` option rather than
 * the existence of the route — a site with no downloadable tables has a route that 404s, which is
 * what it would have anyway. A blank `exportPath` setting registers nothing.
 */
$path = Plugin::getInstance()->getSettings()->normalizedExportPath();

if ($path !== null) {
    Route::get($path.'/{handle}/{format?}', DownloadController::class)
        ->where('handle', '[A-Za-z0-9_\-]+')
        ->where('format', 'csv|json|html|xlsx')
        ->name('legs.download');
}
