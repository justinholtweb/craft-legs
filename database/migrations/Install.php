<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Database\Migrations;

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Legs\Elements\Table as LegsTable;

/**
 * Two tables, split the way Craft splits `elements` and `elements_sites`.
 *
 * `legs_tables` holds what a table *is* — its handle, where it comes from, how it is presented.
 * `legs_table_content` holds what it *says*, per site, because a table on a Spanish site is the
 * same table with different words in it.
 *
 * The grid lives in one JSON column rather than a row per cell: tables are small, always read
 * whole, and never queried cell-wise.
 *
 * A site upgrading from Legs 5 already has both tables with this shape, so each is only created
 * when it is missing.
 */
class Install extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legs_tables')) {
            Schema::create('legs_tables', function (Blueprint $table) {
                $table->integer('id')->primary();
                $table->string('handle', 255);
                $table->text('options')->nullable();
                $table->string('source', 32)->default(LegsTable::SOURCE_MANUAL);
                $table->text('sourceConfig')->nullable();
                $table->string('translationMethod', 16)->default(LegsTable::TRANSLATION_NONE);
                // Denormalised purely so the element index can sort by size without decoding
                // every grid on the page. The per-site truth is whatever that site's grid says.
                $table->integer('rowCount')->default(0);
                $table->integer('colCount')->default(0);
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->unique(['handle']);
                $table->index(['source']);

                $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('legs_table_content')) {
            Schema::create('legs_table_content', function (Blueprint $table) {
                $table->integer('id');
                $table->integer('siteId');
                $table->text('caption')->nullable();
                $table->text('description')->nullable();
                $table->mediumText('data')->nullable();
                $table->dateTime('lastRefreshedAt')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->primary(['id', 'siteId']);
                $table->index(['siteId']);

                $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
                $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate();
            });
        }
    }

    /**
     * Uninstalling removes the tables as elements too — Craft only drops the plugin's own tables,
     * and the cascade runs the other way — along with their search index rows.
     */
    public function down(): void
    {
        $ids = DB::table(Table::ELEMENTS)->where('type', LegsTable::class)->pluck('id')->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ([Table::SEARCHINDEX, Table::SEARCHINDEXQUEUE] as $searchTable) {
                if (Schema::hasTable($searchTable)) {
                    DB::table($searchTable)->whereIn('elementId', $chunk)->delete();
                }
            }

            DB::table(Table::ELEMENTS)->whereIn('id', $chunk)->delete();
        }

        Schema::dropIfExists('legs_table_content');
        Schema::dropIfExists('legs_tables');
    }
}
