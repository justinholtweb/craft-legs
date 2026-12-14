<?php

/**
 * Legs 6 GraphQL checks.
 *
 * Needs tests/Integration/fixtures.php first. Run inside the plugin-testing-craft6 container:
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-craft6-web php artisan tinker --execute "require '/var/www/ports/craft-legs/tests/Integration/graphql.php';" < /dev/null
 *
 * Every query goes through Craft's own `Gql::executeQuery()` against an in-memory schema — nothing
 * is saved to project config. GraphQL types are cached per process, so each schema runs in a
 * child process of its own (`LEGS_GQL_CASE`); the parent creates the tables and the entry, runs
 * the children, and cleans up.
 */

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\Str;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Gql\Interfaces\TableInterface;
use JustinHoltWeb\Legs\Models\CellMerge;
use JustinHoltWeb\Legs\Models\RenderOptions;
use JustinHoltWeb\Legs\Models\TableData;
use JustinHoltWeb\Legs\Plugin;

$GLOBALS['legsGql'] = ['passed' => 0, 'failed' => 0];

if (! function_exists('legsGqlCheck')) {
    function legsGqlCheck(string $label, callable $test): void
    {
        try {
            $result = $test();

            if ($result === true) {
                $GLOBALS['legsGql']['passed']++;
                echo "  ✓ $label\n";

                return;
            }

            $GLOBALS['legsGql']['failed']++;
            echo "  ✗ $label\n    ".(is_string($result) ? $result : 'returned '.var_export($result, true))."\n";
        } catch (Throwable $e) {
            $GLOBALS['legsGql']['failed']++;
            echo "  ✗ $label\n    ".get_class($e).': '.$e->getMessage()."\n    ".$e->getFile().':'.$e->getLine()."\n";
        }
    }
}

$check = 'legsGqlCheck';
$section = fn (string $title) => print "\n$title\n";

if (! defined('SECTION_HANDLE')) {
    define('SECTION_HANDLE', 'legs6');
    define('ENTRY_TYPE', 'legs6Page');
}

$plugin = Plugin::getInstance();
app(Plugins::class)->switchEdition('legs', Plugin::EDITION_PRO);

if (($case = getenv('LEGS_GQL_CASE')) !== false && $case !== '') {
    $state = json_decode(base64_decode((string) getenv('LEGS_GQL_STATE')), true);
    $site = Sites::getPrimarySite();
    $sectionModel = Sections::getSectionByHandle(SECTION_HANDLE);
    $scope = ['sites.'.$site->uid.':read', 'sections.'.$sectionModel->uid.':read'];

    foreach ($sectionModel->getEntryTypes() as $entryType) {
        $scope[] = 'entrytypes.'.$entryType->uid.':read';
    }

    $scope = array_merge($scope, match ($case) {
        'all', 'lite' => ['legsTables.all:read', 'elements.inactive:read'],
        'one' => ['legsTables.'.$state['uids']['open'].':read'],
        'mutate' => array_merge(['sections.'.$sectionModel->uid.':save', 'legsTables.all:read'], array_map(fn ($t) => 'entrytypes.'.$t->uid.':save', $sectionModel->getEntryTypes())),
        default => [],
    });

    if ($case === 'lite') {
        app(Plugins::class)->switchEdition('legs', Plugin::EDITION_LITE);
    }

    Cms::config()->gql->enableCaching = false;
    $schema = new GqlSchema(['name' => "Legs check $case", 'uid' => (string) Str::uuid(), 'scope' => $scope]);
    $gql = app(Gql::class);
    $run = fn (string $query) => $gql->executeQuery($schema, $query, [], null, true);
    $h = $state['handles'];
    $handleList = json_encode(array_values($h));

    $section("Schema: $case");

    if ($case === 'all') {
        $check('legsTables returns live tables and leaves out a disabled one', function () use ($run, $h, $handleList) {
            $result = $run("{ legsTables(handle: $handleList) { handle } }");
            $handles = array_column($result['data']['legsTables'] ?? [], 'handle');
            sort($handles);
            $expected = [$h['open'], $h['other']];
            sort($expected);

            return $handles === $expected ?: json_encode($result);
        });

        $check('a schema that may see inactive elements still cannot ask for a trashed table', function () use ($run, $h) {
            $result = $run("{ legsTables(handle: \"{$h['trashed']}\", trashed: true) { handle } }");

            return ($result['data']['legsTables'] ?? null) === [] ?: json_encode($result);
        });

        $check('legsTableCount agrees with legsTables', function () use ($run, $handleList) {
            $result = $run("{ legsTableCount(handle: $handleList) }");

            return ($result['data']['legsTableCount'] ?? null) === 2 ?: json_encode($result);
        });

        $check('legsTable(handle:) returns the table, with its element fields', function () use ($run, $h) {
            $result = $run("{ legsTable(handle: \"{$h['open']}\") { id uid title handle caption source translatable rowCount colCount embedCode } }");
            $table = $result['data']['legsTable'] ?? null;

            return $table
                && $table['handle'] === $h['open']
                && $table['title'] === 'GraphQL open'
                && $table['caption'] === 'Prices'
                && $table['source'] === 'manual'
                && $table['translatable'] === false
                && $table['rowCount'] === 5
                && $table['colCount'] === 4
                && $table['embedCode'] === "{legs:{$h['open']}:render}"
                ?: json_encode($result);
        });

        $grid = $run("{ legsTable(handle: \"{$h['open']}\") { grid {
            headerRows footerRows rowCount colCount
            columns { index label align sortAs sortable metadata }
            header { index cells { col text html colspan rowspan } }
            rows { index class cells { col text html colspan rowspan label sortValue metadata } }
            footer { index cells { col text } }
            merges { row col rowspan colspan }
        } } }");
        $g = $grid['data']['legsTable']['grid'] ?? null;

        $check('the grid query runs without errors', fn () => $g !== null && empty($grid['errors']) ?: json_encode($grid));

        $check('header, body and footer are split by the stored counts', function () use ($g) {
            return array_column($g['header'], 'index') === [0]
                && array_column($g['rows'], 'index') === [1, 3]
                && array_column($g['footer'], 'index') === [4]
                && $g['headerRows'] === 1 && $g['footerRows'] === 1
                ?: json_encode([$g['header'], $g['rows'], $g['footer']]);
        });

        $check('a hidden row is left out', fn () => ! in_array(2, array_column($g['rows'], 'index'), true) ?: 'row 2 present');

        $check('a hidden column is left out of columns and cells, a metadata column is kept and flagged', function () use ($g) {
            $columns = array_column($g['columns'], 'index');
            $cols = array_column($g['rows'][1]['cells'], 'col');
            $meta = array_values(array_filter($g['rows'][1]['cells'], fn ($c) => $c['col'] === 3))[0] ?? null;
            $metaColumn = array_values(array_filter($g['columns'], fn ($c) => $c['index'] === 3))[0] ?? null;

            return $columns === [0, 1, 3]
                && $cols === [0, 1, 3]
                && ($meta['metadata'] ?? null) === true
                && ($metaColumn['metadata'] ?? null) === true
                ?: json_encode(['columns' => $g['columns'], 'row' => $g['rows'][1]]);
        });

        $check('a merge arrives as a colspan on its anchor and swallows the covered cell', function () use ($g) {
            $first = $g['rows'][0]['cells'];

            return $first[0]['col'] === 0 && $first[0]['colspan'] === 2 && $first[1]['col'] === 3
                && $g['merges'] === [['row' => 1, 'col' => 0, 'rowspan' => 1, 'colspan' => 2]]
                ?: json_encode([$first, $g['merges']]);
        });

        $check('cell HTML is sanitized — no script survives', function () use ($g) {
            $html = $g['rows'][0]['cells'][0]['html'];

            return ! str_contains($html, '<script') && str_contains($html, '<strong>') ?: $html;
        });

        $check('body cells carry their column label and a sort value', function () use ($g) {
            $cell = $g['rows'][1]['cells'][1];

            return $cell['label'] === 'Price' && $cell['sortValue'] !== null ?: json_encode($cell);
        });

        $check('formulas arrive evaluated, not as source', function () use ($g) {
            $text = $g['footer'][0]['cells'][1]['text'] ?? null;

            return $text !== null && ! str_starts_with($text, '=') && str_contains($text, '30') ?: json_encode($g['footer']);
        });

        $check('options reflect the table, Pro features included', function () use ($run, $h) {
            $result = $run("{ legsTable(handle: \"{$h['open']}\") { options { searchable paginate perPage formulas responsive } } }");
            $o = $result['data']['legsTable']['options'] ?? null;

            return $o === ['searchable' => true, 'paginate' => true, 'perPage' => 10, 'formulas' => true, 'responsive' => 'scroll'] ?: json_encode($result);
        });

        $check('html renders the table, and takes per-call overrides in embed syntax', function () use ($run, $h) {
            $result = $run("{ legsTable(handle: \"{$h['open']}\") { plain: html compact: html(options: \"compact,nonsense=1\") } }");
            $t = $result['data']['legsTable'] ?? [];

            return str_contains($t['plain'] ?? '', '<table') && ! str_contains($t['plain'], 'legs-compact')
                && str_contains($t['compact'] ?? '', 'legs-compact')
                ?: json_encode($result);
        });

        $check('the type exposes no source config', function () use ($run) {
            $result = $run('{ __type(name: "LegsTable") { fields { name } } }');
            $fields = array_column($result['data']['__type']['fields'] ?? [], 'name');

            return $fields !== [] && ! in_array('sourceConfig', $fields, true) && in_array('grid', $fields, true) ?: json_encode($fields);
        });

        $check('an inline Legs field resolves to its own grid', function () use ($run, $state) {
            $result = $run("{ entry(id: {$state['entryId']}) { ... on ".ENTRY_TYPE.'_Entry { legs6Inline { caption grid { rows { cells { text } } } options { striped } html } } } }');
            $inline = $result['data']['entry']['legs6Inline'] ?? null;

            return $inline
                && $inline['caption'] === 'Inline'
                && ($inline['grid']['rows'][0]['cells'][0]['text'] ?? null) === 'x'
                && str_contains($inline['html'], '<table')
                ?: json_encode($result);
        });

        $check('a reference field returns granted, live tables only — the disabled one is dropped', function () use ($run, $state, $h) {
            $result = $run("{ entry(id: {$state['entryId']}) { ... on ".ENTRY_TYPE.'_Entry { legs6Ref { handle } } } }');
            $handles = array_column($result['data']['entry']['legs6Ref'] ?? [], 'handle');

            return $handles === [$h['open'], $h['other']] ?: json_encode($result);
        });
    }

    if ($case === 'one') {
        $check('legsTables returns only the granted table', function () use ($run, $h, $handleList) {
            $result = $run("{ legsTables(handle: $handleList) { handle } }");

            return array_column($result['data']['legsTables'] ?? [], 'handle') === [$h['open']] ?: json_encode($result);
        });

        $check('legsTable for an ungranted table is null, by handle or by id', function () use ($run, $h, $state) {
            $byHandle = $run("{ legsTable(handle: \"{$h['other']}\") { handle } }");
            $byId = $run("{ legsTable(id: {$state['ids']['other']}) { handle } }");

            return array_key_exists('legsTable', $byHandle['data'] ?? []) && $byHandle['data']['legsTable'] === null
                && $byId['data']['legsTable'] === null
                ?: json_encode([$byHandle, $byId]);
        });

        $check('legsTableCount counts only the granted table', function () use ($run, $handleList) {
            $result = $run("{ legsTableCount(handle: $handleList) }");

            return ($result['data']['legsTableCount'] ?? null) === 1 ?: json_encode($result);
        });

        $check('a reference field cannot reach an ungranted table', function () use ($run, $state, $h) {
            $result = $run("{ entry(id: {$state['entryId']}) { ... on ".ENTRY_TYPE.'_Entry { legs6Ref { handle } } } }');

            return array_column($result['data']['entry']['legs6Ref'] ?? [], 'handle') === [$h['open']] ?: json_encode($result);
        });

        $check('status and trashed arguments are not offered without the inactive grant', function () use ($run, $h) {
            $result = $run("{ legsTables(handle: \"{$h['trashed']}\", trashed: true) { handle } }");

            return ! empty($result['errors']) && empty($result['data']['legsTables']) ?: json_encode($result);
        });
    }

    if ($case === 'none') {
        $check('no grant, no legsTables query', function () use ($run) {
            $result = $run('{ legsTables { handle } }');

            return ! array_key_exists('legsTables', $result['data'] ?? []) ?: json_encode($result);
        });

        $check('no grant, no legsTable query', function () use ($run, $h) {
            $result = $run("{ legsTable(handle: \"{$h['open']}\") { handle } }");

            return ! array_key_exists('legsTable', $result['data'] ?? []) ?: json_encode($result);
        });

        $check('no grant, no reference field on the entry type', function () use ($run, $state) {
            $result = $run("{ entry(id: {$state['entryId']}) { ... on ".ENTRY_TYPE.'_Entry { legs6Ref { handle } } } }');

            return ! empty($result['errors']) && ! isset($result['data']['entry']['legs6Ref']) ?: json_encode($result);
        });

        $check('an inline field still resolves — it is the entry’s own content', function () use ($run, $state) {
            $result = $run("{ entry(id: {$state['entryId']}) { ... on ".ENTRY_TYPE.'_Entry { legs6Inline { caption } } } }');

            return ($result['data']['entry']['legs6Inline']['caption'] ?? null) === 'Inline' ?: json_encode($result);
        });
    }

    if ($case === 'lite') {
        $check('Lite reports the downgraded options and leaves formulas unevaluated', function () use ($run, $h) {
            $result = $run("{ legsTable(handle: \"{$h['open']}\") { options { searchable paginate formulas } grid { footer { cells { text } } } } }");
            $t = $result['data']['legsTable'] ?? null;

            return $t
                && $t['options'] === ['searchable' => false, 'paginate' => false, 'formulas' => false]
                && str_starts_with($t['grid']['footer'][0]['cells'][1]['text'], '=')
                ?: json_encode($result);
        });
    }

    if ($case === 'mutate') {
        $mutation = 'save_'.SECTION_HANDLE.'_'.ENTRY_TYPE.'_Entry';

        $check('a mutation sets the inline table, options it leaves out keeping the field’s defaults', function () use ($run, $state, $mutation) {
            $result = $run(sprintf(
                'mutation { %s(id: %d, legs6Inline: { data: { cells: [["Size", "Chest"], ["S", "36"], ["M", "40"]], headerRows: 1, columns: [{}, { align: right }] }, options: { compact: true, responsive: stack }, caption: "Sizes" }) { id } }',
                $mutation,
                $state['entryId'],
            ));

            if (! empty($result['errors'])) {
                return json_encode($result['errors']);
            }

            $entry = Entry::find()->id($state['entryId'])->status(null)->one();
            $inline = $entry?->getFieldValue('legs6Inline');

            return $inline && $inline->data->cell(2, 0) === 'M' && $inline->caption === 'Sizes'
                && $inline->options->compact === true && $inline->options->responsive === 'stack'
                && $inline->options->sortable === true && $inline->data->columns[1]->align === 'right'
                ?: json_encode($inline?->toArray());
        });

        $check('a mutation sets a reference field by ID, dropping an ID that isn’t a table', function () use ($run, $state, $mutation) {
            $result = $run(sprintf('mutation { %s(id: %d, legs6Ref: [%d, 99999999]) { id } }', $mutation, $state['entryId'], $state['ids']['other']));

            if (! empty($result['errors'])) {
                return json_encode($result['errors']);
            }

            $entry = Entry::find()->id($state['entryId'])->status(null)->one();
            $ref = $entry?->getFieldValue('legs6Ref');
            $ids = $ref instanceof Table ? [$ref->id] : array_map(fn ($t) => $t->id, $ref?->all() ?? []);

            return $ids === [$state['ids']['other']] ?: json_encode($ids);
        });
    }

    echo "__COUNTS__ {$GLOBALS['legsGql']['passed']} {$GLOBALS['legsGql']['failed']}\n";

    if ($case === 'lite') {
        app(Plugins::class)->switchEdition('legs', Plugin::EDITION_PRO);
    }

    return;
}

// -----------------------------------------------------------------------------------------------
// Parent: tables and an entry, the children, cleanup.
// -----------------------------------------------------------------------------------------------

$suffix = substr(md5((string) microtime(true)), 0, 6);
$handles = [
    'open' => "gql-open-$suffix",
    'other' => "gql-other-$suffix",
    'disabled' => "gql-disabled-$suffix",
    'trashed' => "gql-trashed-$suffix",
];
$tables = [];
$entry = null;

$makeTable = function (string $key, string $title) use ($plugin, $handles, &$tables): Table {
    $table = new Table;
    $table->title = $title;
    $table->handle = $handles[$key];
    $table->setData(TableData::fromRows([['a'], ['b']], 1));

    if (! $plugin->tables->saveTable($table)) {
        throw new RuntimeException(implode('; ', $table->errors()->all()));
    }

    $tables[$key] = $table;

    return $table;
};

$section('Fixtures');

$check('the tables save', function () use ($plugin, $handles, $makeTable, &$tables) {
    $open = new Table;
    $open->title = 'GraphQL open';
    $open->handle = $handles['open'];
    $open->caption = 'Prices';

    $data = TableData::fromRows([
        ['Item', 'Price', 'Notes', 'Tags'],
        ['<strong>Tea</strong><script>alert(1)</script>', '10', 'n', 'cat:hot'],
        ['Secret', '99', 'n', 'cat:x'],
        ['Cake', '20', 'n', 'cat:sweet'],
        ['Total', '=SUM(B2,B4)', '', ''],
    ], 1);
    $data->footerRows = 1;
    $data->rows[2]->hidden = true;
    $data->columns[2]->hidden = true;
    $data->columns[3]->hidden = true;
    $data->columns[3]->metadata = true;
    $data->merges[] = new CellMerge(1, 0, 1, 2);
    $open->setData($data->normalize());

    $options = new RenderOptions;
    $options->searchable = true;
    $options->paginate = true;
    $options->perPage = 10;
    $options->formulas = true;
    $open->setOptions($options);

    if (! $plugin->tables->saveTable($open)) {
        return implode('; ', $open->errors()->all());
    }

    $tables['open'] = $open;
    $makeTable('other', 'GraphQL other');

    $disabled = $makeTable('disabled', 'GraphQL disabled');
    $disabled->enabled = false;

    if (! $plugin->tables->saveTable($disabled)) {
        return 'disable: '.implode('; ', $disabled->errors()->all());
    }

    $trashed = $makeTable('trashed', 'GraphQL trashed');
    $plugin->tables->deleteTable($trashed);

    return true;
});

$check('the merge on the open table survived the save', function () use (&$tables) {
    $fresh = Plugin::getInstance()->tables->getTableById($tables['open']->id);

    return count($fresh->getData()->merges) === 1 ?: json_encode($fresh->getData()->toArray()['merges']);
});

$check('an entry with an inline table and three references saves', function () use (&$tables, &$entry) {
    $section = Sections::getSectionByHandle(SECTION_HANDLE);
    $type = array_values(array_filter($section->getEntryTypes(), fn ($t) => $t->handle === ENTRY_TYPE))[0] ?? null;

    if (! $type) {
        return 'no '.ENTRY_TYPE.' entry type';
    }

    $entry = new Entry;
    $entry->sectionId = $section->id;
    $entry->typeId = $type->id;
    $entry->title = 'Legs GraphQL check';
    $entry->setAuthorIds([1]);
    $entry->setFieldValue('legs6Inline', [
        'data' => TableData::fromRows([['h'], ['x']], 1)->toArray(),
        'options' => (new RenderOptions)->toArray(),
        'caption' => 'Inline',
    ]);
    $entry->setFieldValue('legs6Ref', [$tables['open']->id, $tables['other']->id, $tables['disabled']->id]);

    return Elements::saveElement($entry) ?: implode('; ', $entry->errors()->all());
});

$section('Schema components');

$check('the schema editor offers the whole library and each table', function () use (&$tables) {
    $components = app(Gql::class)->getAllSchemaComponents();
    $legs = $components['queries']['Legs tables'] ?? [];

    return isset($legs['legsTables.all:read'], $legs['legsTables.'.$tables['open']->uid.':read'])
        ?: 'got '.json_encode(array_keys($legs));
});

$check('a table names both scopes that grant it', function () use (&$tables) {
    $scopes = Table::gqlScopesByContext($tables['open']);

    return $scopes === ['legsTables.all', 'legsTables.'.$tables['open']->uid] ?: json_encode($scopes);
});

$check('the base type is the table interface', fn () => Table::baseGqlType()->name === TableInterface::getName());

if ($entry && isset($tables['open'], $tables['other'])) {
    $state = base64_encode(json_encode([
        'handles' => $handles,
        'uids' => ['open' => $tables['open']->uid],
        'ids' => ['open' => $tables['open']->id, 'other' => $tables['other']->id],
        'entryId' => $entry->id,
    ]));

    // `mutate` last: it rewrites the entry the read cases look at.
    foreach (['none', 'one', 'all', 'lite', 'mutate'] as $case) {
        $process = proc_open(
            ['php', 'artisan', 'tinker', '--execute', "require '".__FILE__."';"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['LEGS_GQL_CASE' => $case, 'LEGS_GQL_STATE' => $state] + getenv(),
        );
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $counted = false;

        foreach (explode("\n", (string) $output) as $line) {
            if (preg_match('/^__COUNTS__ (\d+) (\d+)$/', trim($line), $m)) {
                $GLOBALS['legsGql']['passed'] += (int) $m[1];
                $GLOBALS['legsGql']['failed'] += (int) $m[2];
                $counted = true;

                continue;
            }

            if (trim($line) !== '' && ! str_contains($line, 'DEPRECATED')) {
                echo $line."\n";
            }
        }

        if (! $counted) {
            $GLOBALS['legsGql']['failed']++;
            echo "  ✗ case $case did not finish\n";
        }
    }
}

$section('Cleanup');

$check('the fixtures delete', function () use (&$tables, &$entry) {
    if ($entry) {
        Elements::deleteElement($entry, true);
    }

    foreach ($tables as $table) {
        Elements::deleteElement($table, true);
    }

    return true;
});

app(Plugins::class)->switchEdition('legs', Plugin::EDITION_PRO);

echo "\n{$GLOBALS['legsGql']['passed']} passed, {$GLOBALS['legsGql']['failed']} failed\n";
