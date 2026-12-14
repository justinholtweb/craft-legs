# Legs 6 — Craft CMS 6 Plugin

Legs for Craft CMS 6 (branch `6.0.0`, worktree `~/Sites/craft6-ports/craft-legs`). The Craft 5 line
lives on `main` in `~/Sites/craft-legs`; read its CLAUDE.md for the product and the design. This
file is what is different here.

## Rules

- **Native Craft 6 only.** No `craftcms/yii2-adapter`, no `yiisoft/*`, no `craft\…` classes.
  `~/Sites/plugin-testing-craft6/bin/port-check craft-legs` must stay green.
- PHP 8.5, `declare(strict_types=1)`, Pint, Larastan level 5.
- MCP tool names and schemas are shared with Legs 5.3+ (`src/Mcp/Schemas.php` is the same file on
  both lines, give or take the element-class wording). Change them on both, or not at all.

## Layout

- `src/Plugin.php` — registration: element/field types, GraphQL, commands, `$scripts`/`$styles`
  (CP), `$publishables` (`resources/modules` → CP ES modules, `resources/dist` → front-end runtime),
  `$siteTemplateRoots` (`_legs` → `resources/site`, so `templates/_legs/table.twig` overrides).
- `src/Elements/Table.php` + `Queries/TableQuery.php` + `Validation/TableRules.php` — the element.
  Its own row is written in `afterSave()` with `DB::upsert`; the query joins `legs_table_content` on
  `elements_sites.siteId`. `TableQuery::ref()` exists because `ElementRefs` only calls `ref()` when
  the query has one.
- `src/Ui/Controls/GridControl.php` + `resources/modules/grid-control.js` + `legs-editor.js` — the
  grid editor as a CP control (`legs:grid`), registered by `resources/js/legs-cp.js` through
  `window.Cp.booting`. No build step: the module imports `vue` from the CP's import map.
- `src/Http/Controllers/TablesController.php` — the index (core `elements/Index`) and a Ui screen
  for a table; `routes/cp.php`, `routes/web.php` (front-end downloads).
- `src/Mcp/LegsTools.php`, `src/RichText/CkeditorIntegration.php` (CKEditor 6 package + sanitizer).
- `database/migrations/Install.php` (final schema) and `2026_12_06_000000_upgrade_to_craft_6.php`
  (class renames, query element types).

## Traps found while porting

- **Never name a top-level Ui form field `data`.** The CP's form object has a `data()` method; a
  field of that name shadows it, the screen throws `_.data is not a function` on submit and nothing
  saves. The table screen's grid field is `grid`. (Nested values, like the inline field's
  `data` inside its ContentBlock, are fine.)
- **The editor shows cells as HTML.** Always hand it `Renderer::forEditing()`, never the raw grid —
  cells can come from imports, other authors or query tables over anybody's content.
- `Lightswitch` has no `disabled()`; use `->mode(ControlMode::ReadOnly)`.
- Under `artisan tinker --execute`, an included file does not run at global scope: `global $x` in
  a function sees nothing. The test scripts count through `$GLOBALS`.
- GraphQL types are cached per process; each schema case in `tests/Integration/graphql.php` runs
  in its own tinker process (`LEGS_GQL_CASE`).
- The MCP SDK validates arguments after converting them to PHP arrays, so `{}` arrives as `[]`;
  object schemas that may be empty accept an empty array too (`Schemas.php`).

## Testing

All inside the Craft 6 harness (`~/Sites/plugin-testing-craft6`, single site):

```sh
T='docker exec -w /var/www/html ddev-plugin-testing-craft6-web php artisan tinker --execute'
$T "require '/var/www/ports/craft-legs/tests/Integration/fixtures.php';" < /dev/null   # once
$T "require '/var/www/ports/craft-legs/tests/Integration/checks.php';" < /dev/null    # 90 (+9 multi-site, skipped)
$T "require '/var/www/ports/craft-legs/tests/Integration/graphql.php';" < /dev/null   # 36
$T "require '/var/www/ports/craft-legs/tests/Integration/mcp.php';" < /dev/null       # 44
$T "require '/var/www/ports/craft-legs/tests/Integration/cleanup.php';" < /dev/null
docker exec -w /var/www/ports/craft-legs ddev-plugin-testing-craft6-web bash -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --memory-limit=1G'
```

After editing `resources/`: `ddev artisan vendor:publish --tag=legs --force` in the harness.
Don't open CP pages in a browser while the shared queue has jobs unless `queue/run` is blocked.
