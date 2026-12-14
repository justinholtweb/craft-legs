<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Legs\Helpers\LegacyClassMap;
use JustinHoltWeb\Legs\Services\QuerySource;

/**
 * Brings a Legs 5 install onto Legs 6.
 *
 * 1. Legs' classes moved from `justinholtweb\legs\…` to `JustinHoltWeb\Legs\…`. Craft stores class
 *    names in elements, fields, field layouts and project config, so each is rewritten (core does
 *    the same for its own classes in its type migrations).
 * 2. Query-built tables store the element type they list, as Craft 5 named it
 *    (`craft\elements\Entry`); those become Craft 6's names. Categories and tags are left alone —
 *    Craft 6 has no such element types, and the table keeps its last grid until its query is
 *    pointed somewhere else.
 *
 * Ref tags (`{legs:prices:render}`) in rich text name the table by handle and need nothing.
 * Every step only changes what still needs changing, so running it again does nothing, and on a
 * fresh install there is nothing to change.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->renameClasses();
        $this->renameQueryElementTypes();
    }

    private function renameClasses(): void
    {
        $renamed = 0;

        foreach ([Table::ELEMENTS => 'type', Table::FIELDLAYOUTS => 'type', Table::FIELDS => 'type'] as $table => $column) {
            foreach (LegacyClassMap::MAP as $old => $new) {
                $renamed += DB::table($table)->where($column, $old)->update([$column => $new]);
            }
        }

        foreach ([Table::FIELDLAYOUTS => 'config', Table::FIELDS => 'settings'] as $table => $column) {
            foreach (DB::table($table)->whereNotNull($column)->where($column, 'like', '%justinholtweb%')->lazyById() as $row) {
                $updated = LegacyClassMap::replace($row->$column);

                if ($updated !== $row->$column) {
                    DB::table($table)->where('id', $row->id)->update([$column => $updated]);
                    $renamed++;
                }
            }
        }

        $projectConfig = app(ProjectConfig::class);
        $muteEvents = $projectConfig->muteEvents;
        $projectConfig->muteEvents = true;

        try {
            foreach ((array) $projectConfig->get() as $key => $config) {
                $updated = LegacyClassMap::replace($config);

                if ($updated !== $config) {
                    $projectConfig->set((string) $key, $updated, 'Rename Legs classes for Craft 6');
                    $renamed++;
                }
            }

            $projectConfig->saveModifiedConfigData();
        } finally {
            $projectConfig->muteEvents = $muteEvents;
        }

        if ($renamed > 0) {
            Log::info("Legs: renamed Legs 5 class names in {$renamed} places.");
        }
    }

    private function renameQueryElementTypes(): void
    {
        if (! Schema::hasTable('legs_tables')) {
            return;
        }

        foreach (DB::table('legs_tables')->where('source', 'query')->whereNotNull('sourceConfig')->get(['id', 'sourceConfig']) as $row) {
            $config = json_decode((string) $row->sourceConfig, true);

            if (! is_array($config) || ! isset($config['elementType']) || ! is_string($config['elementType'])) {
                continue;
            }

            $type = QuerySource::elementType($config['elementType']);

            if ($type === $config['elementType']) {
                continue;
            }

            $config['elementType'] = $type;
            DB::table('legs_tables')->where('id', $row->id)->update([
                'sourceConfig' => json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    public function down(): void {}
};
