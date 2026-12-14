<?php
/**
 * Legs MCP checks (Craft 5.12.1+).
 *
 * Run inside the plugin-testing container, from the site root:
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-legs/tests/integration/mcp.php
 *
 * Talks to Craft's real MCP server: `php craft mcp/serve` as a subprocess over stdio, the way a
 * desktop client does — as an admin, and as a throwaway user who may view tables but not edit
 * them. Builds a throwaway channel carrying the harness's `legsInline` and `legsRef` fields so
 * core's own `elements_*` tools can be checked reading and writing them. Everything it creates is
 * deleted on the way out, and project config is written back to YAML at both ends so the
 * subprocess sees the same schema this process does.
 */

$root = getcwd();
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use justinholtweb\legs\elements\Table;
use justinholtweb\legs\fields\TableField;
use justinholtweb\legs\mcp\LegsTools;
use justinholtweb\legs\Plugin;

$passed = 0;
$failed = 0;

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();

        if ($result === true) {
            $passed++;
            echo "  ✓ $label\n";

            return;
        }

        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : 'returned ' . var_export($result, true)) . "\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $label\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    " . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

/**
 * One MCP session: initialise, send every request, return the responses keyed by id.
 *
 * @param array<int, array{0: string, 1: array<string, mixed>}> $requests id => [method, params]
 * @return array<int, array<string, mixed>>
 */
function mcp(string $user, array $requests): array
{
    $lines = [
        ['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object)[],
            'clientInfo' => ['name' => 'legs-checks', 'version' => '1'],
        ]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
    ];

    foreach ($requests as $id => [$method, $params]) {
        $lines[] = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object)$params];
    }

    $process = proc_open(
        [PHP_BINARY, getcwd() . '/craft', 'mcp/serve', '--user=' . $user],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start mcp/serve.');
    }

    foreach ($lines as $line) {
        fwrite($pipes[0], json_encode($line) . "\n");
    }

    $responses = [];
    $deadline = time() + 120;
    stream_set_blocking($pipes[1], false);
    $buffer = '';

    while (count($responses) < count($requests) + 1 && time() < $deadline) {
        $chunk = fread($pipes[1], 65536);

        if ($chunk === '' || $chunk === false) {
            usleep(50000);
            continue;
        }

        $buffer .= $chunk;

        while (($newline = strpos($buffer, "\n")) !== false) {
            $message = json_decode(substr($buffer, 0, $newline), true);
            $buffer = substr($buffer, $newline + 1);

            if (is_array($message) && array_key_exists('id', $message)) {
                $responses[(int)$message['id']] = $message;
            }
        }
    }

    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_terminate($process);
    proc_close($process);

    return $responses;
}

/** One tool call's response. */
function call(string $user, string $tool, array $arguments = []): array
{
    return mcp($user, [1 => ['tools/call', ['name' => $tool, 'arguments' => (object)$arguments]]])[1] ?? [];
}

/** A tool result's structured content, or a readable reason it has none. */
function result(array $response): array|string
{
    if (isset($response['error'])) {
        return 'JSON-RPC error: ' . json_encode($response['error']);
    }

    if (($response['result']['isError'] ?? false) === true) {
        return 'tool error: ' . ($response['result']['content'][0]['text'] ?? '?');
    }

    return $response['result']['structuredContent'] ?? 'no structuredContent: ' . json_encode($response);
}

/** A tool error's text, or a reason it wasn't an error. */
function toolError(array $response): string
{
    if (($response['result']['isError'] ?? false) === true) {
        return (string)($response['result']['content'][0]['text'] ?? '');
    }

    return '(not an error: ' . substr(json_encode($response), 0, 300) . ')';
}

/** Every tool a user can see, by name, following `nextCursor`. */
function tools(string $user): array
{
    $tools = [];
    $cursor = null;

    for ($page = 0; $page < 10; $page++) {
        $response = mcp($user, [1 => ['tools/list', $cursor !== null ? ['cursor' => $cursor] : []]])[1] ?? [];

        foreach ($response['result']['tools'] ?? [] as $tool) {
            $tools[$tool['name']] = $tool;
        }

        $cursor = $response['result']['nextCursor'] ?? null;

        if ($cursor === null) {
            break;
        }
    }

    return $tools;
}

/** Switches edition where the `mcp/serve` subprocess will see it: project config, flushed. */
function edition(string $edition): void
{
    Craft::$app->getPlugins()->switchEdition('legs', $edition);
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    Craft::$app->getProjectConfig()->writeYamlFiles(true);
}

$plugin = Plugin::getInstance();
$entries = Craft::$app->getEntries();
$projectConfig = Craft::$app->getProjectConfig();
$fixture = 'legsMcpFixture';
$viewerName = 'legs-mcp-viewer';
$prefix = 'legs-mcp-' . substr(md5((string)microtime(true)), 0, 6);

if (!Plugin::mcpAvailable()) {
    echo 'This harness runs Craft ' . Craft::$app->getVersion() . '; the MCP checks need ' . Plugin::MCP_MIN_CRAFT_VERSION . " or later.\n";
    exit(0);
}

edition(Plugin::EDITION_PRO);

$teardown = function() use ($entries, $projectConfig, $fixture, $viewerName, $prefix): void {
    if ($section = $entries->getSectionByHandle($fixture)) {
        $entries->deleteSection($section);
    }

    if ($type = $entries->getEntryTypeByHandle($fixture)) {
        $entries->deleteEntryType($type);
    }

    if ($viewer = User::find()->username($viewerName)->status(null)->one()) {
        Craft::$app->getElements()->deleteElement($viewer, true);
    }

    foreach (Table::find()->status(null)->siteId('*')->unique()->all() as $table) {
        if (str_starts_with((string)$table->handle, 'legs-mcp-') || str_starts_with((string)$table->title, 'Legs MCP')) {
            Craft::$app->getElements()->deleteElement($table, true);
        }
    }

    $projectConfig->saveModifiedConfigData();
    $projectConfig->writeYamlFiles(true);
};

$teardown();

// -----------------------------------------------------------------------------
section('Fixture');

$inlineField = Craft::$app->getFields()->getFieldByHandle('legsInline');
$refField = Craft::$app->getFields()->getFieldByHandle('legsRef');
$admin = User::find()->admin(true)->status(null)->orderBy(['id' => SORT_ASC])->one();

if (!$inlineField instanceof TableField || !$refField instanceof TableField || $admin === null) {
    echo "The harness needs the legsInline and legsRef fields and an admin.\n";
    exit(1);
}

try {
    $entryType = new EntryType(['name' => 'Legs MCP Fixture', 'handle' => $fixture, 'hasTitleField' => true]);
    $layout = new FieldLayout(['type' => Entry::class]);
    $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
    $tab->setElements([new EntryTitleField(), new CustomField($inlineField), new CustomField($refField)]);
    $layout->setTabs([$tab]);
    $entryType->setFieldLayout($layout);

    if (!$entries->saveEntryType($entryType)) {
        throw new RuntimeException('entry type: ' . json_encode($entryType->getErrors()));
    }

    $section = new Section(['name' => 'Legs MCP Fixture', 'handle' => $fixture, 'type' => Section::TYPE_CHANNEL]);
    $siteSettings = [];

    foreach (Craft::$app->getSites()->getAllSites() as $site) {
        $siteSettings[$site->id] = new Section_SiteSettings(['siteId' => $site->id, 'hasUrls' => false]);
    }

    $section->setSiteSettings($siteSettings);
    $section->setEntryTypes([$entryType]);

    if (!$entries->saveSection($section)) {
        throw new RuntimeException('section: ' . json_encode($section->getErrors()));
    }

    // Someone who may look at tables but not change them.
    $viewer = new User(['username' => $viewerName, 'email' => $viewerName . '@example.test']);
    $viewer->active = true;

    if (!Craft::$app->getElements()->saveElement($viewer, false)) {
        throw new RuntimeException('viewer: ' . json_encode($viewer->getErrors()));
    }

    $sitePermissions = array_map(static fn($site) => 'editsite:' . $site->uid, Craft::$app->getSites()->getAllSites());
    Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, array_merge(['accesscp', strtolower(Plugin::PERMISSION_VIEW)], $sitePermissions));

    $projectConfig->saveModifiedConfigData();
    $projectConfig->writeYamlFiles(true);

    echo "  · channel, entry type and viewer #{$viewer->id} created\n";
} catch (Throwable $e) {
    echo "Couldn’t build the fixture — " . $e->getMessage() . "\n";
    $teardown();
    exit(1);
}

$adminName = (string)$admin->username;

// -----------------------------------------------------------------------------
section('Discovery');

$adminTools = tools($adminName);
$viewerTools = tools($viewerName);
$all = ['legs_tables_list', 'legs_table_get', 'legs_table_export', 'legs_table_create', 'legs_table_update', 'legs_table_import', 'legs_table_duplicate', 'legs_table_refresh', 'legs_table_delete'];

check('an admin sees all nine tools', function() use ($adminTools, $all) {
    $missing = array_diff($all, array_keys($adminTools));

    return $missing === [] ?: 'missing ' . implode(', ', $missing);
});

check('a viewer sees the read tools and none of the write tools', function() use ($viewerTools) {
    $seen = array_values(array_filter(array_keys($viewerTools), static fn($name) => str_starts_with($name, 'legs_')));
    sort($seen);

    return $seen === ['legs_table_export', 'legs_table_get', 'legs_tables_list'] ?: 'saw ' . implode(', ', $seen);
});

check('read tools are read-only, writes are not', function() use ($adminTools) {
    return ($adminTools['legs_table_get']['annotations']['readOnlyHint'] ?? null) === true
        && ($adminTools['legs_table_create']['annotations']['readOnlyHint'] ?? null) === false
        && ($adminTools['legs_table_delete']['annotations']['destructiveHint'] ?? null) === true
        ?: json_encode([$adminTools['legs_table_get']['annotations'] ?? null, $adminTools['legs_table_delete']['annotations'] ?? null]);
});

check('cells is described as rows of strings', function() use ($adminTools) {
    $cells = $adminTools['legs_table_create']['inputSchema']['properties']['cells'] ?? [];

    return ($cells['items']['type'] ?? null) === 'array' && ($cells['items']['items']['type'] ?? null) === ['string', 'number', 'null']
        ?: json_encode($cells);
});

check('options are an object with a closed set of keys', function() use ($adminTools) {
    $options = $adminTools['legs_table_update']['inputSchema']['properties']['options'] ?? [];

    // object, or the empty array the SDK turns `{}` into
    return in_array('object', (array)($options['type'] ?? []), true) && ($options['additionalProperties'] ?? null) === false
        && isset($options['properties']['responsive']['enum'])
        ?: json_encode($options);
});

check('the server instructions explain embeds', function() use ($adminName) {
    $init = mcp($adminName, [])[0] ?? [];
    $instructions = (string)($init['result']['instructions'] ?? '');

    return str_contains($instructions, 'legs_tables_list') && str_contains($instructions, 'data-legs-handle')
        ?: 'instructions: ' . substr($instructions, 0, 300);
});

// -----------------------------------------------------------------------------
section('Writing tables');

$handle = $prefix . '-prices';
$created = result(call($adminName, 'legs_table_create', [
    'title' => 'Legs MCP Prices',
    'handle' => $handle,
    'cells' => [['Item', 'Price'], ['Apple', '1.20'], ['Pear', '0.90'], ['Total', '=SUM(B2:B3)']],
    'footerRows' => 1,
    'caption' => 'Fruit',
    'columns' => [(object)[], ['align' => 'right', 'sortAs' => 'number']],
    'options' => ['formulas' => true, 'striped' => false],
]));

check('create returns the table it made', function() use ($created, $handle) {
    if (!is_array($created)) {
        return $created;
    }

    return $created['handle'] === $handle && $created['rows'] === 4 && $created['cols'] === 2
        && $created['data']['footerRows'] === 1 && $created['caption'] === 'Fruit'
        && $created['options']['striped'] === false && $created['options']['formulas'] === true
        && ($created['data']['columns'][1]['align'] ?? null) === 'right'
        ?: json_encode($created);
});

check('it is a real element with the grid saved', function() use ($plugin, $handle) {
    $table = $plugin->tables->getTableByHandle($handle);

    return $table && $table->getData()->cell(1, 0) === 'Apple' && $table->getData()->footerRows === 1
        ?: 'not found, or grid wrong';
});

check('create hands back the ways to use it', function() use ($created, $handle) {
    return is_array($created)
        && $created['embedCode'] === "{legs:$handle:render}"
        && $created['richText'] === LegsTools::richText($handle)
        && str_contains($created['twig'], "craft.legs.render('$handle')")
        ?: json_encode(is_array($created) ? array_intersect_key($created, array_flip(['embedCode', 'richText', 'twig'])) : $created);
});

check('a taken handle is refused with the reason', function() use ($adminName, $handle) {
    $error = toolError(call($adminName, 'legs_table_create', ['title' => 'Legs MCP Dupe', 'handle' => $handle]));

    return str_contains($error, 'already using the handle') ?: $error;
});

check('a handle that is not a handle is refused before the tool runs', function() use ($adminName) {
    $response = call($adminName, 'legs_table_create', ['title' => 'Legs MCP Bad', 'handle' => '1 bad handle']);

    return isset($response['error']) && ($response['error']['code'] ?? null) === -32602 ?: json_encode($response);
});

check('update changes only what it is given', function() use ($adminName, $handle) {
    $updated = result(call($adminName, 'legs_table_update', [
        'table' => $handle,
        'options' => ['compact' => true],
        'caption' => 'Fruit prices',
    ]));

    if (!is_array($updated)) {
        return $updated;
    }

    return $updated['caption'] === 'Fruit prices' && $updated['options']['compact'] === true
        && $updated['options']['striped'] === false && $updated['data']['cells'][1][0] === 'Apple'
        ?: json_encode($updated);
});

check('new cells keep the column options that still fit', function() use ($adminName, $handle) {
    $updated = result(call($adminName, 'legs_table_update', [
        'table' => $handle,
        'cells' => [['Item', 'Price'], ['Plum', '2'], ['Fig', '3'], ['Total', '=SUM(B2:B3)']],
    ]));

    if (!is_array($updated)) {
        return $updated;
    }

    return $updated['data']['cells'][1][0] === 'Plum' && ($updated['data']['columns'][1]['align'] ?? null) === 'right'
        && $updated['data']['footerRows'] === 1
        ?: json_encode($updated['data']);
});

check('get reads it by handle and by id', function() use ($adminName, $handle, $plugin) {
    $id = $plugin->tables->getTableByHandle($handle)->id;
    $byHandle = result(call($adminName, 'legs_table_get', ['table' => $handle]));
    $byId = result(call($adminName, 'legs_table_get', ['table' => (string)$id]));

    return is_array($byHandle) && is_array($byId) && $byHandle['id'] === $id && $byId['handle'] === $handle
        ?: json_encode([$byHandle, $byId]);
});

check('an unknown table says how to find one', function() use ($adminName) {
    $error = toolError(call($adminName, 'legs_table_get', ['table' => 'no-such-table-anywhere']));

    return str_contains($error, 'legs_tables_list') ?: $error;
});

check('list finds it, with paging', function() use ($adminName, $handle) {
    $listed = result(call($adminName, 'legs_tables_list', ['search' => 'Legs MCP Prices', 'limit' => 5]));

    if (!is_array($listed)) {
        return $listed;
    }

    $handles = array_column($listed['tables'], 'handle');

    return in_array($handle, $handles, true) && $listed['count'] === count($listed['tables']) && array_key_exists('nextOffset', $listed)
        ?: json_encode($listed);
});

check('list filters by source', function() use ($adminName, $handle) {
    $listed = result(call($adminName, 'legs_tables_list', ['source' => 'query', 'limit' => 100]));

    return is_array($listed) && !in_array($handle, array_column($listed['tables'], 'handle'), true)
        ?: json_encode($listed);
});

// -----------------------------------------------------------------------------
section('Export and import');

check('csv export is the cell text', function() use ($adminName, $handle) {
    $exported = result(call($adminName, 'legs_table_export', ['table' => $handle, 'format' => 'csv']));

    return is_array($exported) && str_starts_with($exported['content'], "Item,Price\nPlum,2\n") ?: json_encode($exported);
});

check('grid export evaluates formulas, as the page would', function() use ($adminName, $handle) {
    $exported = result(call($adminName, 'legs_table_export', ['table' => $handle, 'format' => 'grid']));

    if (!is_array($exported)) {
        return $exported;
    }

    $footer = $exported['grid']['footer'][0]['cells'][1]['text'] ?? null;

    return $footer === '5' && $exported['grid']['options']['formulas'] === true ?: json_encode($exported['grid']['footer'] ?? $exported);
});

check('html export is the rendered table, with per-call options', function() use ($adminName, $handle) {
    $exported = result(call($adminName, 'legs_table_export', ['table' => $handle, 'format' => 'html', 'options' => 'striped']));

    return is_array($exported) && str_contains($exported['content'], '<table') && str_contains($exported['content'], 'legs-striped')
        ?: json_encode($exported);
});

check('json export round-trips through import', function() use ($adminName, $handle) {
    $json = result(call($adminName, 'legs_table_export', ['table' => $handle, 'format' => 'json']));
    $copy = result(call($adminName, 'legs_table_create', ['title' => 'Legs MCP Round Trip']));

    if (!is_array($json) || !is_array($copy)) {
        return json_encode([$json, $copy]);
    }

    $imported = result(call($adminName, 'legs_table_import', ['table' => $copy['handle'], 'format' => 'json', 'content' => $json['content']]));

    return is_array($imported) && $imported['source'] === 'import' && $imported['data']['cells'][2][0] === 'Fig'
        && $imported['data']['footerRows'] === 1 && ($imported['data']['columns'][1]['align'] ?? null) === 'right'
        ?: json_encode($imported);
});

check('a table is found by handle or ID, never by title', function() use ($adminName) {
    $imported = result(call($adminName, 'legs_table_import', [
        'table' => 'Legs MCP Round Trip',
        'format' => 'csv',
        'content' => "a,b,c\n1,2,3\n",
    ]));

    // By title isn't a handle — this has to fail cleanly rather than import somewhere.
    return is_string($imported) && str_contains($imported, 'There is no table') ?: json_encode($imported);
});

check('tsv import sniffs nothing and splits on tabs', function() use ($adminName, $plugin) {
    $table = Table::find()->title('Legs MCP Round Trip')->status(null)->one();
    $imported = result(call($adminName, 'legs_table_import', [
        'table' => (string)$table?->id,
        'format' => 'tsv',
        'content' => "x\ty\n1,5\t2\n",
    ]));

    return is_array($imported) && $imported['data']['cells'][1] === ['1,5', '2'] ?: json_encode($imported);
});

check('html without a table is refused with the reason', function() use ($adminName) {
    $table = Table::find()->title('Legs MCP Round Trip')->status(null)->one();
    $error = toolError(call($adminName, 'legs_table_import', ['table' => (string)$table?->id, 'format' => 'html', 'content' => '<p>nothing</p>']));

    return str_contains($error, 'No table found') ?: $error;
});

// -----------------------------------------------------------------------------
section('Duplicate, query tables and delete');

check('duplicate copies the grid under a new handle', function() use ($adminName, $handle) {
    $copy = result(call($adminName, 'legs_table_duplicate', ['table' => $handle, 'title' => 'Legs MCP Copy']));

    return is_array($copy) && $copy['handle'] !== $handle && $copy['title'] === 'Legs MCP Copy'
        && $copy['data']['cells'][1][0] === 'Plum'
        ?: json_encode($copy);
});

$queryHandle = $prefix . '-query';

check('an admin can build a table from a query', function() use ($adminName, $queryHandle) {
    $made = result(call($adminName, 'legs_table_create', [
        'title' => 'Legs MCP Query',
        'handle' => $queryHandle,
        'query' => [
            'elementType' => 'craft\\elements\\Entry',
            'criteria' => ['limit' => 3, 'orderBy' => 'id asc'],
            'columns' => [['label' => 'Title', 'value' => 'title'], ['label' => 'Upper', 'type' => 'template', 'value' => '{title|upper}']],
        ],
    ]));

    return is_array($made) && $made['source'] === 'query' && $made['data']['cells'][0] === ['Title', 'Upper']
        && ($made['query']['trusted'] ?? null) === true && $made['rows'] >= 2
        ?: json_encode($made);
});

check('a query table refuses hand-typed cells', function() use ($adminName, $queryHandle) {
    $error = toolError(call($adminName, 'legs_table_update', ['table' => $queryHandle, 'cells' => [['x']]]));

    return str_contains($error, 'built from an element query') ?: $error;
});

check('refresh rebuilds it', function() use ($adminName, $queryHandle) {
    $refreshed = result(call($adminName, 'legs_table_refresh', ['table' => $queryHandle]));

    return is_array($refreshed) && $refreshed['lastRefreshedAt'] !== null ?: json_encode($refreshed);
});

check('refresh says when there is nothing to refresh', function() use ($adminName, $handle) {
    $error = toolError(call($adminName, 'legs_table_refresh', ['table' => $handle]));

    return str_contains($error, 'isn’t built from an element query') ?: $error;
});

check('source manual keeps the grid and stops rebuilding', function() use ($adminName, $queryHandle) {
    $updated = result(call($adminName, 'legs_table_update', ['table' => $queryHandle, 'source' => 'manual', 'cells' => [['Hand'], ['typed']]]));

    return is_array($updated) && $updated['source'] === 'manual' && $updated['data']['cells'][1][0] === 'typed'
        ?: json_encode($updated);
});

// -----------------------------------------------------------------------------
section('Permissions');

check('a viewer can read', function() use ($viewerName, $handle) {
    $read = result(call($viewerName, 'legs_table_get', ['table' => $handle]));

    return is_array($read) && $read['handle'] === $handle && !isset($read['query']) ?: json_encode($read);
});

check('a viewer cannot write', function() use ($viewerName, $handle) {
    $response = call($viewerName, 'legs_table_update', ['table' => $handle, 'caption' => 'nope']);

    // Hidden from a viewer, so the server answers as if it does not exist.
    return isset($response['error']) || ($response['result']['isError'] ?? false) === true ?: json_encode($response);
});

check('a non-admin query is held to the policy', function() use ($viewerName, $plugin) {
    // Give the viewer edit rights for a moment, and try to list users.
    $viewer = User::find()->username($viewerName)->status(null)->one();
    $permissions = Craft::$app->getUserPermissions()->getPermissionsByUserId($viewer->id);
    Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, array_merge($permissions, [strtolower(Plugin::PERMISSION_MANAGE)]));

    try {
        $error = toolError(call($viewerName, 'legs_table_create', [
            'title' => 'Legs MCP Users',
            'query' => ['elementType' => 'craft\\elements\\User', 'columns' => [['value' => 'email']]],
        ]));
    } finally {
        Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, $permissions);
    }

    return str_contains($error, 'Only an admin') && !Table::find()->title('Legs MCP Users')->status(null)->exists() ?: $error;
});

// -----------------------------------------------------------------------------
section('Legs fields through core’s element tools');

$entryId = null;

check('the inline field’s schema is the grid document', function() use ($adminName, $fixture) {
    $section = Craft::$app->getEntries()->getSectionByHandle($fixture);
    $schema = result(call($adminName, 'elements_field_schema', ['type' => 'entries', 'context' => ['sectionId' => $section->id]]));

    if (!is_array($schema)) {
        return $schema;
    }

    $inline = $schema['schema']['properties']['legsInline'] ?? $schema['properties']['legsInline'] ?? null;

    return is_array($inline) && in_array('object', (array)$inline['type'], true)
        && isset($inline['properties']['data']['properties']['cells'])
        ?: json_encode($schema);
});

check('elements_create sets both Legs fields', function() use ($adminName, $fixture, $handle, $plugin, &$entryId) {
    $section = Craft::$app->getEntries()->getSectionByHandle($fixture);
    $entryType = Craft::$app->getEntries()->getEntryTypeByHandle($fixture);
    $tableId = $plugin->tables->getTableByHandle($handle)->id;
    $made = result(call($adminName, 'elements_create', [
        'type' => 'entries',
        'attributes' => ['sectionId' => $section->id, 'typeId' => $entryType->id, 'title' => 'Legs MCP entry'],
        'fields' => [
            'legsInline' => [
                'data' => ['cells' => [['Size', 'Chest'], ['S', '36'], ['M', '40']], 'headerRows' => 1],
                'options' => ['compact' => true],
                'caption' => 'Sizes',
            ],
            'legsRef' => [$tableId],
        ],
    ]));

    if (!is_array($made)) {
        return $made;
    }

    $entryId = $made['element']['id'] ?? $made['id'] ?? null;
    $entry = $entryId ? Entry::find()->id($entryId)->status(null)->one() : null;
    $inline = $entry?->getFieldValue('legsInline');
    $ref = $entry?->getFieldValue('legsRef');

    return $inline && $inline->data->cell(2, 0) === 'M' && $inline->caption === 'Sizes' && $inline->options->compact === true
        && ($ref instanceof Table ? $ref->id === $tableId : ($ref?->first()?->id === $tableId))
        ?: json_encode($made);
});

check('a partial options object keeps the field’s other defaults', function() use (&$entryId) {
    $entry = $entryId ? Entry::find()->id($entryId)->status(null)->one() : null;
    $inline = $entry?->getFieldValue('legsInline');

    return $inline && $inline->options->sortable === true ?: json_encode($inline?->options?->toArray());
});

check('elements_get reads the inline table back in the shape it was written', function() use ($adminName, &$entryId) {
    $read = result(call($adminName, 'elements_get', ['type' => 'entries', 'id' => $entryId]));

    if (!is_array($read)) {
        return $read;
    }

    $element = $read['element'] ?? $read;
    $inline = $element['legsInline'] ?? null;

    return is_array($inline) && ($inline['data']['cells'][1] ?? null) === ['S', '36'] && ($inline['caption'] ?? null) === 'Sizes'
        ?: json_encode($element);
});

check('elements_update rejects a value that isn’t a grid', function() use ($adminName, &$entryId) {
    $error = toolError(call($adminName, 'elements_update', ['type' => 'entries', 'id' => $entryId, 'fields' => ['legsInline' => 'just text']]));

    return str_contains($error, 'legsInline') ?: $error;
});

check('a reference to a missing table is dropped, not saved', function() use ($adminName, &$entryId) {
    result(call($adminName, 'elements_update', ['type' => 'entries', 'id' => $entryId, 'fields' => ['legsRef' => [99999999]]]));
    $entry = Entry::find()->id($entryId)->status(null)->one();
    $ref = $entry?->getFieldValue('legsRef');

    return $ref === null || ($ref instanceof \craft\elements\ElementCollection && $ref->isEmpty()) ?: get_debug_type($ref);
});

// -----------------------------------------------------------------------------
section('Edition limits');

check('Lite refuses a new table past its limit', function() use ($adminName, $plugin) {
    edition(Plugin::EDITION_LITE);

    try {
        // The fixture tables alone are more than Lite holds.
        $error = $plugin->tables->canCreate()
            ? '(this install still has room on Lite, so the limit can’t be tested)'
            : toolError(call($adminName, 'legs_table_create', ['title' => 'Legs MCP Over']));
    } finally {
        edition(Plugin::EDITION_PRO);
    }

    return str_contains($error, 'Lite holds up to') ?: $error;
});

check('Lite switches Pro options off on the way in', function() use ($adminName, $handle) {
    edition(Plugin::EDITION_LITE);

    try {
        $updated = result(call($adminName, 'legs_table_update', ['table' => $handle, 'options' => ['searchable' => true, 'responsive' => 'stack']]));
    } finally {
        edition(Plugin::EDITION_PRO);
    }

    return is_array($updated) && $updated['options']['searchable'] === false && $updated['options']['responsive'] === 'scroll'
        ?: json_encode($updated);
});

// -----------------------------------------------------------------------------
section('Delete');

check('a viewer cannot delete', function() use ($viewerName, $handle) {
    $response = call($viewerName, 'legs_table_delete', ['table' => $handle]);

    return isset($response['error']) || ($response['result']['isError'] ?? false) === true ?: json_encode($response);
});

check('delete trashes the table and frees its handle', function() use ($adminName, $handle, $plugin) {
    $deleted = result(call($adminName, 'legs_table_delete', ['table' => $handle]));

    return is_array($deleted) && $deleted['deleted'] === true && !$plugin->tables->handleIsTaken($handle)
        ?: json_encode($deleted);
});

// -----------------------------------------------------------------------------
section('Cleanup');

$teardown();

check('the fixture is gone', fn() => $entries->getSectionByHandle($fixture) === null
    && !User::find()->username($viewerName)->status(null)->exists()
    && !Table::find()->title('Legs MCP*')->status(null)->siteId('*')->exists());

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
