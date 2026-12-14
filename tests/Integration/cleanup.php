<?php

// Removes everything the Legs 6 test scripts create.
//
// docker exec -w /var/www/html ddev-plugin-testing-craft6-web php artisan tinker --execute "require '/var/www/ports/craft-legs/tests/Integration/cleanup.php';" < /dev/null

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\Legs\Elements\Table;

foreach (Entry::find()->section('legs6')->status(null)->trashed(null)->all() as $entry) {
    Elements::deleteElement($entry, true);
}

if ($section = Sections::getSectionByHandle('legs6')) {
    Sections::deleteSection($section);
}

if ($type = EntryTypes::getEntryTypeByHandle('legs6Page')) {
    EntryTypes::deleteEntryType($type);
}

foreach (['legs6Inline', 'legs6Ref'] as $handle) {
    if ($field = Fields::getFieldByHandle($handle)) {
        Fields::deleteField($field);
    }
}

foreach (User::find()->username(['legs6viewer', 'legs-manager-*'])->status(null)->all() as $user) {
    Elements::deleteElement($user, true);
}

$prefixes = ['gql-', 'legs-mcp-', 'legs6-', 'legs-check-', 'legs-query-check', 'legs-second', 'legs-reused', 'smoke-'];

foreach (Table::find()->siteId('*')->unique()->status(null)->trashed(null)->all() as $table) {
    foreach ($prefixes as $prefix) {
        if (str_starts_with((string) $table->handle, $prefix) || str_starts_with((string) $table->title, 'Legs MCP') || str_starts_with((string) $table->title, 'GraphQL ')) {
            Elements::deleteElement($table, true);
            break;
        }
    }
}

echo 'cleaned'.PHP_EOL;
