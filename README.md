# Legs

Build a table once, use it anywhere.

Legs is a table plugin for Craft CMS 6. (Legs 5 is the Craft 5 line.) Authors edit tables in a spreadsheet-style grid in the
control panel; visitors get a real, accessible `<table>` that sorts, searches and pages without
you writing a line of table markup or wiring up DataTables.

If you have used TablePress on WordPress, you already know the shape of it — with a few things
WordPress cannot do, like building a table from an element query.

---

## Requirements

- Craft CMS 6.0.0-beta.1 or later
- PHP 8.5 or later

No `craftcms/yii2-adapter` needed: Legs 6 is a native Craft 6 (Laravel) plugin. Coming from Legs 5?
Read [UPGRADING.md](UPGRADING.md).

Optional:

- [craftcms/ckeditor](https://github.com/craftcms/ckeditor) 6 — adds a toolbar button
- `phpoffice/phpspreadsheet` — XLSX import and export (Pro)

## Installation

```sh
composer require justinholtweb/craft-legs:^6.0@beta
php artisan craft:plugin:install legs
```

---

## Four ways to put a table on a page

A table you build in **Legs → Tables** gets a handle. Everything below refers to that handle.

**1. In rich text**, with a reference tag:

```
{legs:price-list:render}
```

This works in CKEditor and in any other field built on `craftcms/html-field` —
including plain HTML fields — because Craft parses reference tags over every rich-text value
itself. There is no template change, no output filter, and nothing to configure. With CKEditor
installed, a toolbar button writes the tag for you.

A tag can also carry options for that one appearance:

```
{legs:price-list:render(compact,!striped,perPage=10)}
```

A bare name turns something on, `!name` turns it off, `name=value` sets it, and anything you
leave out follows the table's own settings. **No spaces** — Craft's reference-tag pattern ends at
the first space. The toolbar button writes these for you: pick a table, click the gear, and set
only what should differ here.

**2. In a template**, with the `craft.legs` variable:

```twig
{{ craft.legs.render('price-list') }}
{{ craft.legs.render('price-list', { paginate: true, perPage: 10 }) }}
```

**3. With the filter or function**, whichever reads better where you are:

```twig
{{ 'price-list'|legs }}
{{ legs('price-list') }}
{{ entry.specTable|legs }}
```

**4. With a Legs field** on an entry, which comes in two modes (see below):

```twig
{{ entry.specTable.render() }}
```

Every one of these lands on the same renderer, so a table looks and behaves the same wherever it
came from.

---

### In Blade

Craft 6 renders `.blade.php` templates too, with the same API:

```blade
@legs('price-list')
@legs($entry->specs, ['compact' => true])
{{ $legs->embedCode('price-list') }}
```

## The field

A Legs field holds one of two things, chosen in the field's settings:

- **Its own table** — the grid lives on the element, edited inline with the same grid editor the
  control panel uses. Good for a spec table that belongs to one product and nothing else.
- **A table from the library** — the field points at one or more Legs tables, so one edit
  updates every place they appear.

A reference field set to hold **one** table gives templates that table, so `entry.spec.render()`
reads the way you would expect. Set to hold more (or unlimited), it gives an element collection
in the order the author arranged them:

```twig
{% for table in entry.relatedTables %}
    <h2>{{ table.title }}</h2>
    {{ table.render() }}
{% endfor %}
```

Inline and single-reference fields both give templates something with `.render()`, `.data` and
`.options`, so switching a field between those two modes does not rewrite your templates.

---

## The grid editor

- Type, `Tab` and `Enter` to move. Tabbing off the last cell adds a row, like a spreadsheet.
- **Paste a spreadsheet into any cell** and the grid fills out from there, growing as needed —
  Excel, Numbers, Google Sheets, or any tab- or comma-delimited text.
- Insert and delete rows and columns, mark header and footer rows, transpose, undo and redo.
- Cells accept HTML — a link, a `<strong>`, an image — sanitized whenever they are shown, in the editor too. Turn
  that off in the settings if you would rather cells were plain text.

## Tables on a multi-site install

Every table exists on every site — an embed on the Spanish page has to be able to find it — but
each table decides whether it *says* the same thing everywhere:

- **The same on all sites** (the default) — one grid, copied to every site on save.
- **Translated per site** — a grid per site, edited independently. A new translation starts as a
  copy of what was there, so an author opens something to edit rather than an empty grid.

The editor gets Craft's usual site switcher in the breadcrumbs, and every way of rendering a
table resolves it in the site being rendered: `{legs:prices:render}` on the Spanish page renders
the Spanish grid, and a Legs field on a translated entry points at the translation.

Add a site later and Craft's resave jobs give existing tables a presence on it. Legs does not
wait for that queue to drain: a table that has no row for a site yet is still found (and still
renders) using the content it does have.

## Data in and out

| Format | Import | Export |
|---|---|---|
| CSV / TSV (delimiter sniffed) | ✓ | ✓ |
| JSON — a grid, or a list of records | ✓ | ✓ |
| HTML — a pasted `<table>`, colspans and all | ✓ | ✓ |
| XLSX / XLS / ODS | Pro | Pro |

The JSON export is the round-trip format: it carries options, merges and column settings, so a
table can be moved between sites whole. CSV is deliberately lossy — there is nowhere in a CSV to
put a merged cell.

XLSX needs PhpSpreadsheet, which Legs suggests rather than requires — a 10 MB dependency should
not be the price of an install that only ever pastes from Sheets:

```sh
composer require phpoffice/phpspreadsheet
```

### Letting visitors download a table

Export is available on the front end too, but never by default. Tick **Downloadable** on a table
and it gets a route:

```
/legs/export/price-list/csv     /legs/export/price-list/json
/legs/export/price-list/html    /legs/export/price-list/xlsx   (Pro)
```

Link to it with `exportUrl()`, which returns null — so the button never renders — for a table
that is missing, disabled, or has not opted in:

```twig
{% set csv = craft.legs.exportUrl('price-list', 'csv') %}
{% if csv %}<a href="{{ csv }}" download>Download this table (CSV)</a>{% endif %}
```

The opt-in is the whole gate, which is why it is per table: a handle is short and guessable, and
a table nobody has embedded yet is not one you have decided to publish. Everything the route
refuses — wrong handle, no opt-in, a format this edition cannot serve — it refuses as a 404, so
the difference cannot be used to enumerate your library.

Move the route with the `exportPath` setting, or blank it to register no route at all. The
serialisers are also on the variable directly, for a site that would rather send the file itself:

```twig
{{ craft.legs.csv('price-list') }}      {# and .json() and .html() #}
```

## Tables built from an element query (Pro)

A table can be defined as a query instead of typed by hand: pick an element type, give it
criteria, and define what each column reads — an attribute, a custom field, or an object template.

```
Element type   Entries
Criteria       {"section": "products", "orderBy": "title asc", "limit": 200}
Columns        Product   attribute   title
               Price     field       price
               Link      template    <a href="{{ element.url }}">Details</a>
```

**Who can query what.** A query runs in the queue with no user and can be published as a download,
so someone with **Manage tables** who isn't an admin can query entries, categories, assets, tags
and Commerce products/variants — not users or other plugins' elements — can't add template columns
or list sensitive attributes (passwords, email and IP addresses), and gets live content only. An
admin's query runs as written. Anyone else's template columns run only inside Craft's Twig sandbox
(`enableTwigSandbox`, Craft 5.9+). The rules apply on save and on every rebuild; an admin re-saving
a table built before 5.1.1 marks it as theirs.

The grid is **materialised**, not resolved at render: a table on a busy page must not run an
element query per request. Saving a matching element queues a rebuild on a short debounce, so a
resave of 400 entries costs one rebuild rather than four hundred. You can also rebuild on a
schedule instead:

```sh
php artisan legs:tables:refresh
```

## Formulas (Pro)

Cells starting with `=` are calculated when the table renders:

```
=SUM(B2:B9)        =AVERAGE(C2:C10)      =ROUND(B2*1.2, 2)
=MIN(B2:B9)        =MAX(B2:B9)           =MEDIAN(B2:B9)
=COUNT(A2:A9)      =PRODUCT(B2:B3)       =ABS(D4)
```

References are spreadsheet-style (`B7`, `$B$7`), ranges work, and a formula may reference another
formula. Numbers are read out of formatted cells, so `=SUM(B2:B4)` works over `$1,200.00`. The
grid keeps what the author typed; only the render sees the result. Anything that does not parse
shows as `#ERROR!` — the evaluator is arithmetic and a fixed function list, and cannot reach PHP.

---

## The front end

The server renders the whole table. The runtime — one dependency-free ES module, loaded only on
pages that need it — adds:

- **Sorting** by clicking a column heading, with type sniffed per column and the sort value
  computed on the server, so `$1,200.00`, `1.10` and `3/4/25` all sort as what they are.
- **Search** that filters rows as the visitor types (Pro).
- **Pagination** (Pro).
- **Facets of your own**, by way of metadata columns — see below.
- **Responsive stacking**, where each row becomes a labelled card below the breakpoint (Pro).
  The alternative — scroll sideways — is free and is the default.

With JavaScript off, a visitor still gets every row of a complete, accessible table.

### Metadata columns

Search reads a row's text, including cells hidden with CSS. A column marked `hidden` **and**
`metadata` is rendered as a visually hidden cell instead of being left out of the page, which
gives a row somewhere to carry a machine-readable token:

```json
{ "columns": [{ "hidden": true, "metadata": true }] }
```

Put something like `cat:technology` in that column and a `<select>` on your page can drive the
search box precisely, instead of hoping a category name does not also occur in a title:

```js
select.addEventListener('change', () => {
    const input = document.querySelector('#my-table-search');
    input.value = select.value;               // e.g. "cat:technology"
    input.dispatchEvent(new Event('input'));
});
```

`hidden` on its own still means what it always did: the column is not part of the page at all.
The second flag exists so that a column an author hid to keep working notes out of sight cannot
start appearing in the source.

### Styling

Legs ships one small stylesheet driven by custom properties. Retheme it without overriding rules:

```css
.legs {
    --legs-accent: #30636f;
    --legs-border: #e3e5e8;
    --legs-stripe: #f7f8f9;
    --legs-head-bg: #f2f4f6;
    --legs-pad-y: 0.55rem;
    --legs-pad-x: 0.75rem;
}
```

Or turn the stylesheet off entirely in the settings and style the markup yourself.

### Overriding the markup

Copy the plugin's `src/templates/_render/table.twig` to `templates/_legs/table.twig` in your site
and it takes over. Everything that needs a decision — which rows are headers, which cells a merge
swallows, what a column sorts as, what a stacked cell is labelled — has already been made and
handed to the template as `head`, `body`, `foot` and `columns`, so an override changes
presentation and cannot accidentally change correctness.

---

## GraphQL

Headless sites read tables through Craft's GraphQL API. Nothing is exposed until a schema is
given tables: in **GraphQL → Schemas**, the **Legs tables** group offers *Query for all tables,
including ones created later*, and one checkbox per table.

```graphql
{
  legsTable(handle: "price-list") {
    title
    caption
    grid {
      columns { index label align sortAs }
      header { cells { html colspan rowspan } }
      rows { cells { html text label sortValue colspan rowspan metadata } }
      footer { cells { html } }
    }
    options { sortable searchable paginate perPage responsive }
    html(options: "compact,perPage=10")
  }
}
```

- `legsTables`, `legsTable` and `legsTableCount` take Craft's usual element arguments (`site`,
  `id`, `limit`, `orderBy`, `search`…) plus `handle` and `source` (`manual`, `import`, `query`).
- `grid` is the renderer's own layout as data, so a front end that draws the table itself gets
  what the Twig template gets: header, body and footer rows; rows and columns the author hid left
  out (a metadata column stays, with `metadata: true` — never show those cells); merges applied as
  `colspan`/`rowspan` (and listed in `merges`, in stored-grid coordinates); cell HTML sanitized or
  escaped by the same rule as on the page; formulas already evaluated; a `sortValue` per cell.
  Raw cell source is never exposed.
- `options` are the presentation options in force on your edition — Lite reports search,
  pagination, stacking and formulas as off, as the renderer would.
- `html` is the table rendered by your table template, with optional per-call overrides in embed
  syntax. It does not bring Legs' stylesheet or runtime with it; include those yourself if you
  want them.
- **The Legs field** appears on its element's type. In inline mode it is a `LegsInlineTable`
  (`caption`, `grid`, `options`, `html`) and needs no grant of its own — it is the element's own
  content. In reference mode it returns `LegsTable`s (one, or a list when the field holds more
  than one), only appears in schemas that were given tables, and leaves out any table the schema
  was not given.
- Only live tables are returned: a disabled table, or one in the trash, is never served, whatever
  the schema's other grants. A query-backed table's criteria never leave the server.
- **Mutations** can set a Legs field. In inline mode it takes a `LegsInlineTableInput` — the field's
  own stored shape, `{ data: { cells, headerRows, footerRows, columns, rows, merges }, options,
  caption }` — and replaces the whole value; options you leave out take the field's defaults. In
  reference mode it takes a list of table IDs, and IDs that aren't tables are dropped.

```graphql
mutation {
  save_products_default_Entry(id: 12, specs: {
    data: { cells: [["Size", "Chest"], ["S", "36"], ["M", "40"]], headerRows: 1 }
    options: { compact: true }
  }) { id }
}
```

---

## AI agents (MCP)

Legs adds tools to Craft's MCP server, so an agent connected to your site (`php artisan
craft:mcp:serve --user=…` for a desktop client, or Craft's HTTP MCP endpoint) can work with the
table library the way an author does in the control panel. The tools, their names and their
schemas are the same as Legs 5.3's.

| Tool | Does | Needs |
|---|---|---|
| `legs_tables_list` | Lists the library: handle, name, size, how it was built, embed code. Search, filter by source, page. | View tables |
| `legs_table_get` | One table: its cells as stored, header/footer counts, column and row options, merges, presentation options, and how to use it (`embedCode`, `richText`, `twig`). | View tables |
| `legs_table_export` | CSV, the JSON round-trip document, the rendered HTML, or `grid` — what the renderer shows, formulas evaluated. | View tables |
| `legs_table_create` | A new table from `cells` (rows of strings), or from an element `query` (Pro). | Create and edit tables |
| `legs_table_update` | Changes only what it's given. `cells` replaces the grid; `options` are merged in. | Create and edit tables |
| `legs_table_import` | Replaces a grid from CSV, TSV, the JSON export, or HTML with a `<table>`. | Create and edit tables |
| `legs_table_duplicate` | Copies a table under a new handle. | Create and edit tables |
| `legs_table_refresh` | Rebuilds a query-built table now (Pro). | Create and edit tables |
| `legs_table_delete` | Moves a table to the trash and frees its handle. | Delete tables |

Every tool checks the user's Legs permissions, and the rules are the control panel's: Lite's
three-table limit, Pro options switched off on Lite, handle validation, and the query-table trust
policy — a non-admin's query is limited to content element types, with no template columns and no
`status` criterion. On a multi-site install the user also needs permission to edit the site they
name. Tables are found by handle or ID.

Every client is told, on connect, how a table gets into rich text: insert the table's `richText`
markup — `<div class="legs-embed" data-legs-handle="…">{legs:…:render}</div>`, which is what the
editor button inserts — into a CKEditor or plain HTML field.

**Legs fields** take part in Craft's own `elements_*` and `drafts_*` tools. `elements_field_schema`
describes a Legs field in inline mode as the grid document above, and in reference mode as a list of
table IDs; `elements_create` and `elements_update` set them, and `elements_get` reads them back —
inline values in the shape they were written, referenced tables as elements, filtered by what the
agent's user may see.

---

## Rich-text editors

The integration is an *editing affordance only*. Rendering is Craft's own reference-tag parsing,
so an embed keeps working if CKEditor is removed or an author types the tag by hand.

**CKEditor 6**: open the field's settings and drag the **Table** button into the toolbar. It
inserts:

```html
<div class="legs-embed" data-legs-handle="price-list">{legs:price-list:render}</div>
```

Legs tells CKEditor's HTML sanitizer to keep the `data-legs-*` attributes on that `div`, so the
editor recognises the embed again when the entry is reopened.

Redactor has no Craft 6 version, so Legs 6 drops its Redactor button. Embeds written in Redactor
are plain ref tags and keep rendering after Craft's Redactor-to-CKEditor conversion.

---

## Editions

|  | Lite (free) | Pro |
|---|---|---|
| Library tables | 3 | unlimited |
| Grid editor, CSV/JSON/HTML import and export | ✓ | ✓ |
| Rich-text embedding (CKEditor) | ✓ | ✓ |
| Field type, both modes, multi-select references | ✓ | ✓ |
| Per-site (translated) tables | ✓ | ✓ |
| Per-embed option overrides | ✓ | ✓ |
| Sorting | ✓ | ✓ |
| Search, pagination, responsive stacking | — | ✓ |
| Merged cells | — | ✓ |
| Formulas | — | ✓ |
| Element-query tables and scheduled refresh | — | ✓ |
| GraphQL (queries, the field, mutations, schema permissions) | ✓ | ✓ |
| MCP tools for AI agents | ✓ | ✓ |
| XLSX import and export | — | ✓ |

A lapsed Pro licence **downgrades** rather than breaks: stored options are left untouched, the
control panel keeps showing them, and the front end serves the Lite feature set until the licence
is renewed.

---

## Settings

Configurable in **Settings → Legs**, or in `config/craft/legs.php`. The **Control Panel** group renames
Legs in the sidebar and changes its icon — pick one of Craft's icons, or paste an SVG. An override
set in Craft's own **Settings → Control Panel Navigation** still takes precedence.

```php
return [
    'navLabel' => null,             // the sidebar label; null for “Legs”
    'navIcon' => null,              // a Craft icon name for the sidebar, e.g. 'table'
    'navIconSvg' => null,           // or one <svg> element, sanitized when drawn; wins over navIcon
    'registerCss' => true,          // Legs' stylesheet, when a table renders
    'registerJs' => true,           // the runtime, when a table needs one
    'allowHtmlInCells' => true,     // sanitized whenever a cell is shown
    'htmlSanitizer' => null,        // one of Craft's HTML sanitizers by name; null for the default
    'defaultOptions' => [],         // render options handed to every new table
    'exportPath' => 'legs/export',  // front-end download route; blank registers none
    'refreshOnElementSave' => true, // rebuild query tables when a matching element is saved
    'refreshInterval' => 3600,
];
```

## Console commands

```sh
php artisan legs:tables:list                       # list every table
php artisan legs:tables:refresh                    # rebuild all query-backed tables
php artisan legs:tables:refresh --handle=team      # rebuild one
php artisan legs:tables:export price-list --format=json
php artisan legs:tables:import price-list ./prices.csv
```

Legs 5's names (`legs/tables/refresh`, …) still work as aliases.

## Permissions

- **View tables** — see the Legs section and use the picker
  - **Create and edit tables**
  - **Delete tables**

---

## Licence

Proprietary. See [LICENSE.md](LICENSE.md).
