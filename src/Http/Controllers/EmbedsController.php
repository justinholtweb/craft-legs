<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Http\Controllers;

use Illuminate\Http\JsonResponse;
use JustinHoltWeb\Legs\Plugin;
use JustinHoltWeb\Legs\Services\Tables;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Feeds the table picker the CKEditor button opens.
 */
class EmbedsController
{
    public function __invoke(Tables $tables): JsonResponse
    {
        $rows = [];

        foreach ($tables->getAllTables() as $table) {
            $rows[] = [
                'id' => $table->id,
                'handle' => $table->handle,
                'title' => $table->title,
                'size' => t('{rows} × {cols}', ['rows' => $table->rowCount, 'cols' => $table->colCount], category: 'legs'),
                'embedCode' => $table->getEmbedCode(),
                'cpEditUrl' => $table->getCpEditUrl(),
            ];
        }

        $canCreate = $tables->canCreate() && (bool) currentUser()?->can(Plugin::PERMISSION_MANAGE);

        return response()->json([
            'tables' => $rows,
            'newTableUrl' => $canCreate ? cp_url('legs/tables/new') : null,
            'isPro' => Plugin::getInstance()->isPro(),
            // Labelled here rather than in the JS so the picker carries no dictionary of its own.
            'options' => [
                ['name' => 'compact', 'label' => t('Compact', category: 'legs'), 'type' => 'toggle'],
                ['name' => 'striped', 'label' => t('Striped rows', category: 'legs'), 'type' => 'toggle'],
                ['name' => 'bordered', 'label' => t('Cell borders', category: 'legs'), 'type' => 'toggle'],
                ['name' => 'sortable', 'label' => t('Sortable', category: 'legs'), 'type' => 'toggle'],
                ['name' => 'searchable', 'label' => t('Searchable', category: 'legs'), 'type' => 'toggle', 'pro' => true],
                ['name' => 'paginate', 'label' => t('Paginate', category: 'legs'), 'type' => 'toggle', 'pro' => true],
                ['name' => 'perPage', 'label' => t('Rows per page', category: 'legs'), 'type' => 'number', 'pro' => true],
            ],
            'labels' => [
                'title' => t('Insert a table', category: 'legs'),
                'insert' => t('Insert', category: 'legs'),
                'cancel' => t('Cancel', category: 'legs'),
                'options' => t('Options for this embed', category: 'legs'),
                'inherit' => t('Anything left alone follows the table’s own settings.', category: 'legs'),
                'on' => t('On', category: 'legs'),
                'off' => t('Off', category: 'legs'),
                'empty' => t('No tables yet.', category: 'legs'),
                'createOne' => t('Create one', category: 'legs'),
            ],
        ]);
    }
}
