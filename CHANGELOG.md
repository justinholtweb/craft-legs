# Release Notes for Legs

## 6.0.0-beta.1 - 2026-12-14

Legs for Craft CMS 6: a native Craft 6 (Laravel) port, with no `craftcms/yii2-adapter`. Upgrading
from Legs 5? Read the [upgrade guide](https://github.com/justinholtweb/craft-legs/blob/6.0.0/UPGRADING.md).

### Added

- Everything in Legs 5.3.0 — the MCP tools, the sidebar label and icon, Legs fields in GraphQL
  mutations — on Craft 6. Legs fields describe themselves to Craft's `elements_*` and `drafts_*`
  MCP tools directly, and an agent reading a reference field gets the tables it may see.
- Blade: `@legs('handle')`, and the `legs` global as `$legs`.
- The grid editor is a Craft 6 control panel control: the table screen and Legs fields in the entry
  editor use the same one.

### Changed

- Requires Craft CMS 6 and PHP 8.5.
- Cells are cleaned by Craft's HTML sanitizers (`htmlSanitizer` setting) in place of HTML Purifier.
- The table screen is a Craft 6 screen: options in the sidebar, Download, Replace from a file,
  Refresh, Duplicate and Delete in the Save menu, and a site menu in the breadcrumbs.
- Console commands are `php artisan legs:tables:list|refresh|export|import`; Legs 5's names are
  aliases.
- A non-admin's template column in a query table always runs inside Craft's Twig sandbox.

### Removed

- The Redactor button (Redactor has no Craft 6 version). Existing embeds keep rendering.

## 5.3.0 - 2026-12-14
### Added

- **Tools for AI agents on Craft's MCP server** (Craft 5.12.1+). `legs_tables_list`,
  `legs_table_get`, `legs_table_export`, `legs_table_create`, `legs_table_update`,
  `legs_table_import`, `legs_table_duplicate`, `legs_table_refresh` and `legs_table_delete` let an
  agent read and maintain the table library under the same permissions, edition limits and
  query-table policy as the control panel. Every client is told on connect how to embed a table in
  rich text. On older Craft 5 releases nothing changes. See [AI agents (MCP)](README.md#ai-agents-mcp).
- **Legs fields in GraphQL mutations, and in Craft's own `elements_*` MCP tools.** An inline field
  takes its stored shape (`LegsInlineTableInput`: `data`, `options`, `caption`); a reference field
  takes table IDs.
- **Sidebar label and icon.** Settings → Legs → Control Panel renames Legs in the sidebar and
  changes its icon: one of Craft's icons, or a pasted SVG, sanitized every time it's drawn.

### Security

- **The grid editor no longer runs markup from a cell.** It shows cells as HTML, and a cell holding
  something like `<img onerror=…>` — typed by another author, imported, or pulled in by a query
  table from content anybody could write — ran script in the browser of whoever opened the table
  or the entry. Cells now reach the editor through the same purifier the front end uses.

### Fixed

- Duplicating a table failed validation ("could not be duplicated because it doesn't validate").
  The copy now gets a free handle from its new title.

## 5.2.1 - 2026-10-13
### Fixed

- **Sortable headers are column headers again** ([#4](https://github.com/justinholtweb/craft-legs/issues/4)).
  The runtime gave each sortable `<th>` `role="button"`, which replaced its column header role:
  screen readers stopped announcing it as a header or reading its sort state, and axe reported a
  critical `aria-allowed-attr` violation (WCAG 4.1.2) for every sortable column. Each header now
  keeps its role and its `aria-sort`, and a real `<button>` inside it does the sorting — the
  WAI-ARIA sortable table pattern. It looks the same; keyboard and click behave as before. A
  header that contains a link keeps it, and gets a separate “Sort by …” button over the arrow.
  If you turn `registerCss` off and style tables yourself, style `.legs-sort-button` (and
  `.legs-sort-button-icon`), or the browser's default button look will show in your headers.

## 5.2.0 - 2026-10-09
### Added

- **GraphQL.** `legsTables`, `legsTable` and `legsTableCount` queries, a `LegsTable` type and the
  Legs field in both modes, so a headless site can read its tables. `grid` hands out the
  renderer's own layout as data — header, body and footer rows, visible columns, merges as spans,
  purified cell HTML, evaluated formulas and sort values — alongside `options` and an optional
  rendered `html`. Schemas get nothing until they're given tables: the whole library, or one
  table at a time. Disabled and trashed tables are never served, and a query-backed table's
  criteria stay on the server. Available on Lite and Pro.

## 5.1.1 - 2026-10-02

### Security

- **Query tables are an admin's to point at anything but content.** The *Manage tables* permission
  was enough to build a table from users — email addresses and password hashes included — or to add
  a template column reading `craft.app.config.db.password`, and then offer it as a public download.
  Someone who isn't an admin can now query entries, categories, assets, tags and Commerce products
  and variants only, can't add template columns, can't list sensitive attributes, and gets live
  content only. The rules are enforced when a table is saved and every time it's rebuilt.
- **Template columns not saved by an admin render only inside Craft's Twig sandbox**
  (`enableTwigSandbox`, Craft 5.9+), and render nothing without it. Tables saved before this release
  aren't marked as an admin's, so an admin-built query table using users, other element types or
  template columns fills in again once an admin re-saves it.

### Fixed

- `php craft legs/tables/…` printed an empty handle in its "No table with the handle" message: a
  curly quote straight after `$handle` became part of the variable name.

### Changed

- PHPStan (level 4) and ECS configuration.

## 5.1.0

### Added

- **Front-end export** ([#3](https://github.com/justinholtweb/craft-legs/issues/3)) — a table
  marked **Downloadable** is served at `/legs/export/<handle>/<format>` in CSV, JSON, HTML or
  XLSX (Pro), with `craft.legs.exportUrl()` for the link and `craft.legs.csv()`, `.json()` and
  `.html()` for the strings. Off by default per table; the route moves or turns off with the new
  `exportPath` setting.
- **Metadata columns** ([#2](https://github.com/justinholtweb/craft-legs/issues/2)) — a column
  marked `hidden` *and* `metadata` is rendered as a visually hidden cell instead of being left
  out, so it can carry a token for the runtime's search to match and a site can build precise
  facets of its own. `hidden` on its own is unchanged.

### Fixed

- A column of human-formatted dates left on **Auto** sorted by day of month
  ([#1](https://github.com/justinholtweb/craft-legs/issues/1)): `May 19, 2026` was read as the
  number 19.2026, and `5/19/2026` as 5192026, so the date test was never reached.
- A sortable column that came after a hidden one sorted on nothing, because omitting the hidden
  column put the DOM out of step with the column indexes the runtime sorts by.
- A thousands separator with no decimal part was read as a decimal comma, so `$1,200` came back
  as 1.2 and a price column sorted it below `$950`. Grouping is now decided by the shape of the
  digits: `1,234` and `12,345,678` are grouped, `1,5` and `1,23` are decimals, and `1.234` is
  still 1.234.

## 5.0.0

Initial release.

### Added

- **Tables** as a first-class element type, with a spreadsheet-style grid editor: keyboard
  navigation, paste a whole spreadsheet into any cell, insert/delete/move rows and columns,
  header and footer rows, transpose, undo and redo.
- **Reference-tag embedding** — `{legs:my-table:render}` renders a table inside CKEditor,
  Redactor, or any other `craftcms/html-field` field, with no template changes.
- **CKEditor and Redactor toolbar buttons** that write the tag for you, sharing one table picker.
- **A Legs field** in two modes: its own inline table, or a reference to one or more tables in
  the library — one reference gives templates the table itself, several give a collection in the
  author's order.
- **Per-site tables** — every table exists on every site, and each table chooses whether its
  content is shared or translated per site, with Craft's own site switcher in the editor.
- **Per-embed options** — `{legs:prices:render(compact,!striped,perPage=10)}` overrides
  presentation for one appearance without a second mechanism; the editor toolbar buttons write
  the syntax for you.
- **A front-end runtime** — one dependency-free ES module — adding click-to-sort, search,
  pagination and responsive stacking over server-rendered markup, with sort values computed
  server-side so formatted numbers and dates sort correctly.
- **Import and export**: CSV/TSV with the delimiter sniffed, JSON (grids and record lists), HTML
  tables with colspans preserved as merges, and XLSX via PhpSpreadsheet (Pro, optional
  dependency).
- **Element-query tables** (Pro) — build a table from entries, categories, products or anything
  else, materialised and rebuilt on a debounce when a matching element is saved.
- **Formulas** (Pro) — `=SUM(B2:B9)` and friends, evaluated at render.
- Twig: `craft.legs.render()`, `craft.legs.table()`, `craft.legs.tables()`, a `legs` filter and a
  `legs()` function.
- Console commands for listing, refreshing, importing and exporting.
- Lite and Pro editions, with a lapsed licence downgrading rather than breaking.
