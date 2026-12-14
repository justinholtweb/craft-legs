<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Http\Controllers;

use JustinHoltWeb\Legs\Models\Edition;
use JustinHoltWeb\Legs\Plugin;
use JustinHoltWeb\Legs\Services\Exporter;
use JustinHoltWeb\Legs\Services\Tables;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hands a table to a visitor as a file.
 *
 * Anonymous by necessity — the tables this serves are on public pages — so the *table* carries
 * the permission: nothing here is served unless its author turned `downloadable` on. A handle is
 * short and guessable, and without that gate the route would be a way to read every table in the
 * library, embedded or not.
 *
 * Everything it refuses, it refuses as a 404: a visitor who can tell "not downloadable" from
 * "no such table" can enumerate the library by the difference.
 */
class DownloadController
{
    public function __invoke(Tables $tables, Exporter $exporter, string $handle, string $format = 'csv'): Response
    {
        // Site-aware by omission: the Spanish page downloads the Spanish content of a translated
        // table, the same grid the page itself rendered.
        $table = $tables->getTableByHandle($handle);

        abort_unless($table && $table->getIsDownloadable() && $this->allowsFormat($format), 404);

        [$contents, $mimeType] = match ($format) {
            'json' => [$exporter->toJson($table), 'application/json'],
            'html' => [$exporter->toHtml($table), 'text/html'],
            'xlsx' => [$exporter->xlsxContents($table), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            default => [$exporter->toCsv($table->getData()), 'text/csv'],
        };

        $filename = $exporter->filename($table, $format);

        return response($contents, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'attachment; filename="'.addcslashes($filename, '"\\').'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Which formats this install can actually serve. An unknown format is not quietly served as
     * CSV the way the CP's export is: the CP's caller is a button Legs wrote, and this one is
     * whatever a visitor typed.
     */
    private function allowsFormat(string $format): bool
    {
        return match ($format) {
            'csv', 'json', 'html' => true,
            'xlsx' => Edition::allowsXlsx(Plugin::getInstance()->isPro()),
            default => false,
        };
    }
}
