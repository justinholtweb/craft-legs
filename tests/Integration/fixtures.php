<?php

// Legs 6 test fixtures in the plugin-testing-craft6 harness: two Legs fields (inline and
// reference), an entry type and a channel carrying them, and a user who may view tables but not
// edit them. Idempotent; tests/Integration/cleanup.php removes everything.
//
// docker exec -w /var/www/html ddev-plugin-testing-craft6-web php artisan tinker --execute "require '/var/www/ports/craft-legs/tests/Integration/fixtures.php';" < /dev/null

use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\TitleField;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\Legs\Fields\TableField;
use JustinHoltWeb\Legs\Plugin;

$fail = fn (string $what, $model) => throw new RuntimeException($what.': '.json_encode(method_exists($model, 'errors') ? $model->errors()->all() : $model));

$field = function (string $handle, array $settings) use ($fail) {
    if ($f = Fields::getFieldByHandle($handle)) {
        return $f;
    }

    $f = Fields::createField(['type' => TableField::class, 'name' => ucfirst($handle), 'handle' => $handle] + $settings);
    Fields::saveField($f) || $fail("field $handle", $f);

    return Fields::getFieldByHandle($handle);
};

$inline = $field('legs6Inline', ['mode' => TableField::MODE_INLINE, 'defaultOptions' => ['sortable' => true, 'compact' => false]]);
$ref = $field('legs6Ref', ['mode' => TableField::MODE_REFERENCE, 'maxTables' => 0]);

if (! $type = EntryTypes::getEntryTypeByHandle('legs6Page')) {
    $type = new EntryType(['name' => 'Legs 6 page', 'handle' => 'legs6Page']);
    $type->setFieldLayout(FieldLayout::createFromConfig(['type' => Entry::class, 'tabs' => [['name' => 'Content', 'elements' => [
        ['type' => TitleField::class],
        ['type' => CustomField::class, 'fieldUid' => $inline->uid],
        ['type' => CustomField::class, 'fieldUid' => $ref->uid],
    ]]]]));
    EntryTypes::saveEntryType($type) || $fail('entry type', $type);
    $type = EntryTypes::getEntryTypeByHandle('legs6Page');
}

if (! $section = Sections::getSectionByHandle('legs6')) {
    $section = new Section(['name' => 'Legs 6', 'handle' => 'legs6', 'type' => SectionType::Channel]);
    $siteSettings = [];

    foreach (Sites::getAllSites() as $site) {
        $settings = new SectionSiteSettings;
        $settings->siteId = $site->id;
        $settings->hasUrls = false;
        $settings->enabledByDefault = true;
        $siteSettings[$site->id] = $settings;
    }

    $section->setSiteSettings($siteSettings);
    $section->setEntryTypes([$type]);
    Sections::saveSection($section) || $fail('section', $section);
    $section = Sections::getSectionByHandle('legs6');
}

$viewer = User::find()->username('legs6viewer')->status(null)->one() ?? new User;
$viewer->username = 'legs6viewer';
$viewer->email = 'legs6viewer@legs.test';
$viewer->newPassword = 'legs6-viewer-password';
$viewer->active = true;
$viewer->pending = false;
Elements::saveElement($viewer) || $fail('viewer', $viewer);

$permissions = ['accessCp', 'accessPlugin-legs', Plugin::PERMISSION_VIEW];

foreach (Sites::getAllSites() as $site) {
    $permissions[] = "editSite:{$site->uid}";
}

UserPermissions::saveUserPermissions($viewer->id, $permissions);

echo json_encode([
    'fields' => ['inline' => $inline->id, 'ref' => $ref->id],
    'type' => $type->id,
    'section' => $section->id,
    'viewer' => $viewer->id,
]).PHP_EOL;
