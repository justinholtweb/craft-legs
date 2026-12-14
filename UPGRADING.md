# Upgrading from Legs 5 to Legs 6

Legs 6 runs on Craft CMS 6. It is a native Craft 6 (Laravel) plugin and does not need
`craftcms/yii2-adapter`.

## Before you start

1. Update to **Legs 5.2.1 or later** on Craft 5 and run its migrations. Legs 6 assumes the Legs 5
   database schema is in place (`$minVersionRequired = 5.2.1`).
2. Upgrade Craft itself to 6 by following Craft's own upgrade guide.

## Upgrade

```sh
composer require justinholtweb/craft-legs:^6.0@beta
php artisan craft:up
```

`craft:up` runs Legs' upgrade migration, which:

- renames Legs' stored class names (`justinholtweb\legs\elements\Table` →
  `JustinHoltWeb\Legs\Elements\Table`, `justinholtweb\legs\fields\TableField` →
  `JustinHoltWeb\Legs\Fields\TableField`) in elements, fields, field layouts and project config;
- renames the element type a query-built table lists from Craft 5's name to Craft 6's
  (`craft\elements\Entry` → `CraftCms\Cms\Entry\Elements\Entry`, and the same for assets, users,
  addresses and Commerce products and variants).

It only changes what still needs changing, so running it twice is harmless.

## What carries over

- Every table, its grid on every site, its options, and its query.
- Embeds in rich text. `{legs:handle:render}` names a table by handle, so nothing in your content
  changes.
- Legs fields and their values.
- Settings (project config keys are unchanged), permissions (`legs:viewTables`,
  `legs:manageTables`, `legs:deleteTables`) and the edition.
- Templates: `craft.legs.*`, `{{ 'handle'|legs }}`, `legs()` and `entry.field.render()` work as
  before. A `templates/_legs/table.twig` override is still picked up.
- GraphQL: `legsTables`, `legsTable`, `legsTableCount`, the `LegsTable` and `LegsInlineTable` types,
  mutations on Legs fields, and the `legsTables.*` schema scopes are unchanged.
- MCP: the `legs_*` tools keep their names and schemas, so approvals stored by name still apply.
- The front-end download route (`/legs/export/<handle>/<format>`).

## What changed

| Legs 5 | Legs 6 |
|---|---|
| Cells cleaned by HTML Purifier, `purifierConfig` setting | Cells cleaned by one of Craft's HTML sanitizers, `htmlSanitizer` setting (`config/htmlsanitizer.php`). The old `purifierConfig` value is ignored: if you had a custom Purifier config, recreate it as a sanitizer and choose it in Settings → Legs. |
| CKEditor 4/5 and Redactor buttons | CKEditor 6 button. Redactor has no Craft 6 version; Redactor embeds are plain ref tags and keep rendering after Craft's Redactor-to-CKEditor conversion. |
| `php craft legs/tables/…` | `php artisan legs:tables:list|refresh|export|import`. The old names still work as aliases. |
| `config/legs.php` | `config/craft/legs.php` |
| Query tables over categories or tags | Craft 6 has no categories or tags; Craft converts them to entries. A query table that listed them keeps its last grid until you point its query at the entries' section. |
| Untrusted template columns rendered nothing unless `enableTwigSandbox` was on | They always run inside Craft's Twig sandbox. |
| — | Blade: `@legs('handle')` and `$legs->…` |

## Troubleshooting

- **A Legs field says its type is missing**: the upgrade migration hasn't run. Run
  `php artisan craft:up`.
- **No grid appears on the table screen or in a Legs field**: the CP couldn't load Legs' scripts.
  Republish them with `php artisan vendor:publish --tag=legs --force`.
- **No Table button in CKEditor**: add it to the field's toolbar in the field's settings. It only
  appears on Craft 6's CKEditor (`craftcms/ckeditor` 6).
