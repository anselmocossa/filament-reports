# Changelog

All notable changes to `filament-reports` are documented in this file, in the
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format. The project follows
[Semantic Versioning](https://semver.org/).

## [1.2.3] - 2026-12-07

### Fixed
- The three block widgets (`GraficoDoRelatorio`, `IndicadorDoRelatorio`, `TabelaDoRelatorio`) are
  registered as Livewire components, not as panel widgets. They only live inside the report pages,
  which embed them by Livewire, but as panel widgets Filament's default Dashboard listed them too and
  showed three empty boxes at the end of every app's home page. A dashboard that names its own
  widgets was never affected.

## [1.2.2] - 2026-12-07

### Changed
- Block tables format and behave like any other Filament table. A measure is a `numeric()` column, in the
  number format of the app's language (`app.locale`); a category (year, client number) shows as it comes;
  an empty cell shows the "sem dados" placeholder. Every column sorts from its header, and a saved report
  has the search field beside the column manager. Numbers keep Filament's alignment instead of being
  pushed to the right. Search, sort and pagination run in `records()`, in that order, as the Filament
  docs show for custom data. The page buttons are Filament's too: the paginator uses `onEachSide(0)`,
  as Filament does for its Eloquent tables, so a 50-page table shows `1 2 3 4 ... 49 50`, not every
  page from 1 to 10.

### Fixed
- Table blocks are paginated (10, 25 or 50 rows a page, 10 by default), in the report and in the
  detail of a block. They listed every row at once, up to 500, so a report with a long ranking
  turned into an endless scroll.
- A table that reaches the engine's ceiling (500 rows in a report, 50 in the wizard preview, 2000
  for a ready-made source) says so under its heading: "Primeiras 500 linhas. A lista completa
  está na exportação em Excel.", the same note as the PDF. In the wizard preview only the first
  sentence shows.
- Each table on a report page keeps its own page, as the Filament docs show for custom data:
  every block has its own `identifier()` and the paginator carries that table's page name. The
  detail tables (`detalhe`, `detalheDoBloco`) too. Moving one table to page 3 left the others
  alone, and the page is kept in the address after a reload.
- The row detail table set `paginated([10, 25, 50])` but still listed every row: `records()`
  returned a plain array, which Filament does not paginate. Its search field showed but filtered
  nothing; it now searches the text each cell shows.

## [1.2.1] - 2026-12-04

Fixes found while setting up the first reports of a project on SQL Server whose user table has
no `name` column.

### Fixed
- The report center no longer fails with a 500 when the user model has no `name` column (for
  example a `nome` column with a `name` accessor). The author filter now reads each author through
  the model instead of ordering and plucking `name` in SQL.
- The PDF export no longer runs out of memory on long tables. Each table in the PDF stops at
  `reports.linhas_no_pdf` rows (250 by default) and says that the full list is in the Excel
  export, which keeps every row. A wide table cost dompdf about half a megabyte per row, so a
  thousand rows went past 1 GB.
- Charts with more than one series in the PDF (a line per series, mixed bar and line) carry a
  legend above the plot, so the colours can be told apart on paper.
- Pie, donut and series legends in the PDF show labels up to 34 characters instead of cutting
  them at 18.
- A report without an author (a seeded one, for example) no longer prints "Autor: sem dados" in
  the PDF header: the line is left out.

### Added
- `pdfRows(int $rows)` on the plugin and the matching `linhas_no_pdf` key in
  `config/reports.php`.

### Upgrading
- Nothing to run. A published `config/reports.php` without `linhas_no_pdf` gets the 250-row
  default; add the key or call `pdfRows()` to change it.
- A published PDF view (`resources/views/vendor/reports/pdf/relatorio.blade.php`) keeps working
  but misses the truncation note and the optional author line: copy them from the package view.
- Keep the document logo small. A panel logo of thousands of pixels made dompdf spend hundreds of
  megabytes decoding it; point `companyLogo()` to a PNG of a few hundred pixels.

## [1.2.0] - 2026-12-02

Each company sets the header of its PDF and Excel documents: the name, a subtitle and the logo.
The logo is the panel's own by default.

### Added
- A "Cabeçalho dos documentos" section on the **Definições dos relatórios** screen, saved per
  tenant:
  - the company name (empty: the name of the system);
  - a subtitle in a small rich editor (bold, italic, underline, undo and redo), up to 3 lines, for
    the address, tax number or contact. Anything else is stripped before it is saved;
  - the logo: the system's (the panel `brandLogo`), another one uploaded as PNG or JPG up to
    1 MB, or none. The screen shows the system logo, warns when it is an SVG and says when the
    panel has none.
- The default header (`CabecalhoSimples`) reads, in this order: what the company saved, then the
  plugin, then the tenant name and the panel logo.
- Excel: the logo in A1, the name and the title beside it, and one row per subtitle line (bold,
  italic and underline kept) before the data. A wide logo widens column A instead of covering
  the name.
- Plugin methods `companyName()`, `companySubtitle()`, `companyLogo()` (a path or URL in `public`,
  `null` for the panel logo, `false` for none) and `headerSettings()` (show or hide the section),
  and the matching `cabecalho` block in `config/reports.php`.
- Migration `acrescentar_cabecalho_as_definicoes_dos_relatorios`: a nullable `cabecalho` JSON
  column on `definicoes_de_relatorios`.
- README: a "Document header" section, and new screenshots of the PDF, the Excel and the screen.

### Changed
- `CabecalhoDosDocumentos::subtitulo()` may return `string|Htmlable|null`. A string is still
  escaped in the PDF; an `Htmlable` is printed as it is. Existing bindings that return `?string`
  keep working.
- The **Guardar** button of the settings screen shows when only the header section is there
  (automatic sources turned off by the programmer).

### Upgrading
- Publish and run the new migration:
  `php artisan vendor:publish --tag="reports-migrations"` and `php artisan migrate`. Migrations
  you already have are not published again.
- An SVG logo goes into the PDF only. Excel takes PNG, JPG, GIF and WebP, so with an SVG panel
  logo the Excel shows the name alone; upload a PNG or JPG on the screen to have it there too.
- A project with its own `CabecalhoDosDocumentos` binding keeps it, and the section stays hidden
  (it only shows with the default binding).

## [1.1.0] - 2026-12-02

Everything is now configured on the plugin, as in the other Filament plugins.

### Added
- Methods on `ReportsPlugin::make()` for every setting of `config/reports.php`: `sources()`,
  `autoSources()`, `includeModels()`, `excludeModels()`, `hiddenColumns()`, the bindings
  (`tenant()`, `modules()`, `files()`, `documentHeader()`, `periods()`, `approvalRule()`),
  `permissions()`, `superAdminRole()`, `exportsDisk()`, `exportsFolder()`, `keepRuns()`,
  `rowsPerBlock()`, `chartFont()`, `timezone()`, `userModel()`, `singleTenantId()` and
  `tenantLabel()`. A method wins over the config key; what is not set keeps the config value. The
  values reach the scheduled commands and the queued exports too.
- `hiddenColumns()` adds to the configured hidden columns and never removes them, so `password`
  and the other defaults stay hidden.
- A binding passed to the plugin must implement its contract (`InvalidArgumentException`
  otherwise) and replaces one that was already resolved.
- Navigation: `registerNavigation()`, `navigationLabel()`, `navigationIcon()`,
  `activeNavigationIcon()`, `navigationGroup()` and `navigationSort()`, read per panel. The report
  centre stays out of the menu unless you turn it on.
- `ReportsPlugin::get()`, `ReportsPlugin::current()`, `enabled()` and `isEnabled()`.
- English names for replacing the screens: `centerPage()`, `wizardPage()`, `reportPage()`,
  `settingsPage()` and `resource()`.
- README: a "Configuring the plugin" section, and screenshots of the PDF and the Excel a
  dashboard exports.

### Deprecated
- `centro()`, `assistente()`, `ver()`, `definicoes()` and `recurso()` on the plugin. They still
  work and will be removed in 2.0.

## [1.0.0] - 2026-12-02

First stable release. From here on the public names (package, namespace, plugin class, config
keys, commands, routes and publish tags) follow semantic versioning: they only change in a new
major version. There are no breaking changes from 0.3.0.

### Fixed
- In the wizard's "Fonte e colunas" step, the selected source and the checkboxes were always
  green, whatever the panel's colours: the step had its own palette. It now uses the panel's
  `primary` and `gray` colours, in light and dark mode.

## [0.3.0] - 2026-12-01

The package is renamed to English. This is a breaking release: update the names below.

### Changed
- Package `anselmocossa/filament-relatorios` is now `anselmocossa/filament-reports`, and the
  GitHub repository is `anselmocossa/filament-reports`.
- Namespace `Filament\Relatorios` is now `Filament\Reports`.
- `RelatoriosPlugin` is now `ReportsPlugin` (plugin id `reports`), and `RelatoriosServiceProvider`
  is now `ReportsServiceProvider`.
- Config file `config/relatorios.php` is now `config/reports.php` (keys under `reports.*`), and the
  default export folder is `reports`.
- Publish tags `relatorios-config` and `relatorios-migrations` are now `reports-config` and
  `reports-migrations`; views are under the `reports::` namespace.
- Commands `relatorios:correr-agendamentos` and `relatorios:podar-corridas` are now
  `reports:run-schedules` and `reports:prune-runs`.
- Routes move from `/relatorios` to `/reports`: the wizard is at `/reports/wizard`, the settings at
  `/reports/settings` and the saved-reports resource at `/saved-reports`.
- Test environment variables are now `REPORTS_TEST_*`, with the `reports_plugin_test` database.

### Unchanged
- Database tables, migrations, permission names and the Portuguese interface stay the same, so
  existing reports, runs and schedules keep working after the upgrade.

### Upgrading from 0.2
1. `composer remove anselmocossa/filament-relatorios` and
   `composer require anselmocossa/filament-reports`.
2. Replace `Filament\Relatorios` with `Filament\Reports` and `RelatoriosPlugin` with
   `ReportsPlugin` in your code.
3. Rename `config/relatorios.php` to `config/reports.php`. If you relied on the old export folder,
   set `'pasta' => 'relatorios'`.
4. Update the scheduled commands to `reports:run-schedules` and `reports:prune-runs`.
5. Update links or bookmarks that point to `/relatorios`.

## [0.2.1] - 2026-12-01

First public release on Packagist and GitHub.

### Added
- MIT license, security policy (`SECURITY.md`) and an English README with installation,
  data sources, bindings, permissions and configuration.
- Screenshots taken on the Filament demo, in the `art` folder.
- `.gitattributes`, so the Composer package ships without tests and screenshots.

### Fixed
- In the wizard, choosing "Gráfico" or "Tabela" as the report type left the block's
  "Categoria" field disabled and filled the browser console with Livewire "Entangle Error"
  messages. The block was set without its child fields; it is now filled the same way as
  "Adicionar bloco".
- In the report centre, a long name or description pushed the row actions ("Abrir",
  "Editar") out of the panel. The name column now wraps.

## [0.2.0] - 2026-12-01

Automatic sources: the panel's own screens become report sources, with no code.

### Added
- Every panel resource with a list page is a source (`auto:` plus the resource slug), with the
  columns its table shows: dates (day, week, month and year), measures (sum, average, minimum and
  maximum), categories (text, boolean, enum, `belongsTo` relation) and drill-down columns. There
  is always a count. Only users who can open the screen see the source (the resource's
  `canViewAny()`).
- Left out: columns computed on screen, `$hidden` attributes, JSON and binary columns, resources
  from other packages (unless listed in `incluir`) and screens whose table cannot be built (the
  reason goes to the log).
- A declared source wins over the automatic source of the same model (optional `TemModelo`
  contract).
- Tenant isolation: with tenants and a table that has `tenant_id`, the query and the relation
  labels are filtered by the requested tenant explicitly.
- `fonte_automatica` config: on or off, `modelos.incluir` and `modelos.excluir`,
  `colunas_escondidas` (for every model and per model). It is the ceiling: an administrator can
  never go past it.
- "Definições dos relatórios" screen (button in the centre, `View:DefinicoesDosRelatorios`
  permission): per tenant, turn everything on or off, choose the screens that take part and the
  hidden columns, in menu order.
- The wizard's source step groups the sources: "Fontes da casa" first, then the menu groups, with
  the column count.
- A report whose source was turned off stays in the list with a warning, without Open, Edit or
  Duplicate; its schedules do not run, record the reason and resume when the source comes back.
- `definicoes_de_relatorios` migration; `blocos_relatorio.dominio` grows to 80 characters.
- SQL Server: the label subquery of a relation uses `TOP 1` (`Dialecto::umValor`) and the
  average of integers is no longer truncated (`Dialecto::media`). Covered by unit tests.
- The test suite also runs on SQL Server with `RELATORIOS_TEST_DRIVER=sqlsrv`.

### Changed
- Filament 5 only (`filament/filament: ^5.0`): the settings screen uses Filament 5 components.

### Fixed
- The wizard's "Coluna de data por tipo de dados" section was empty when no source had more than
  one date column.

## [0.1.1] - 2026-12-01

Tried on a second project (the Filament demo: SQLite, Filament 5.6, Laravel 12).

### Added
- `Dialecto::truncarData()` also on SQLite (day, week starting on Monday, month and year).

### Fixed
- The wizard returned a 500 error on Filament 5.6: `maxRules()` and `maxNestingDepth()` of the
  filters only exist in newer versions. They now go through `Compat\ArvoreDeRegras`, and the
  engine still rejects rule trees above the same limits.
- A table on a simple source (a single category) lost its category on save: the preview showed
  it and the report came out with a single row. Removing the category column now removes it.
- On the report page, after two exports in a row, the runs table showed twice, the schedules
  disappeared and the Export button stopped opening: the embedded tables now have their own keys.
- The wizard's examples came from the school product ("Alunos por sexo", "capacidade - turmas"):
  they now use the fields of the chosen source.

## [0.1.0] - 2026-12-01

### Added
- The report centre of the school product becomes a package: centre, wizard, report page,
  saved-reports resource, widgets, query engine, PDF and Excel export, e-mail schedules and
  pruning of old runs.
- Bindings for what changes between projects (tenant, modules, files, document header,
  periods, approval rule), each with a default that works without configuration.
- `Dialecto::truncarData()` to group dates on PostgreSQL and SQL Server.
- A publishable, portable migration with the five tables.
- Works with Laravel Excel 3.1 and 4.

### Fixed
- The exported Excel went to the default disk instead of the exports disk.
- The "Aprovação" measure was offered without a rule to compute it.
- The rank ("Lugar") of tables had no switch in the wizard: it is now a "Lugar" section with
  "Mostrar o lugar", the measure and the group where it restarts (the rank column comes first).
- Years and other categories came out with a thousands separator ("2 026"): a category is shown
  as it comes.
- A long description filled the centre's list: it is cut at 80 characters and shown in full in
  the tooltip.
- The column manager of the wizard's preview tables filled the console with "column is not
  defined": in the preview the columns are chosen in the form and the table has no manager; the
  saved report keeps it.

[1.2.0]: https://github.com/anselmocossa/filament-reports/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/anselmocossa/filament-reports/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/anselmocossa/filament-reports/compare/v0.3.0...v1.0.0
[0.3.0]: https://github.com/anselmocossa/filament-reports/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/anselmocossa/filament-reports/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/anselmocossa/filament-reports/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/anselmocossa/filament-reports/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/anselmocossa/filament-reports/releases/tag/v0.1.0
