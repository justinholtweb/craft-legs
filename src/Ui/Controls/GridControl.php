<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Ui\Controls;

use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\ReadableValueControl;
use CraftCms\Cms\Ui\Contracts\WritableValueControl;
use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\Controls\Control;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use JustinHoltWeb\Legs\Mcp\Schemas;
use JustinHoltWeb\Legs\Services\Renderer;
use Override;

use function CraftCms\Cms\t;

/**
 * The grid editor, as a control: on the table screen and inside an inline Legs field.
 *
 * The control's value is the grid document `TableData` reads — `{cells, headerRows, footerRows,
 * columns, rows, merges}` — so what the editor posts, what is copied between fields and what is
 * stored are one shape. The Vue component (`legs:grid`, an unbundled ES module in
 * `resources/modules/`) mounts the plain-DOM editor and emits its changes as the value.
 *
 * Give it the grid through {@see Renderer::forEditing()}: the editor
 * shows cells as HTML.
 */
class GridControl extends Control implements ReadableValueControl, WritableValueControl
{
    public const string COMPONENT = 'legs:grid';

    private bool $pro = false;

    /**
     * Without JavaScript: the grid document as JSON, editable, which the server reads like any
     * other post.
     */
    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        return Html::textarea((string) ($attributes['name'] ?? ''), $value === null ? '' : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [
            'id' => $attributes['id'] ?? null,
            'class' => ['text', 'code', 'w-full'],
            'rows' => 8,
            'disabled' => $attributes['disabled'] ?? ($attributes['name'] === null),
            'readonly' => $attributes['readonly'] ?? false,
            'aria' => [
                'invalid' => $attributes['aria']['invalid'] ?? null,
                'describedby' => $attributes['aria']['describedby'] ?? null,
            ],
        ])->render();
    }

    public function component(): string
    {
        return self::COMPONENT;
    }

    /** Whether Pro grid features (merges) are on. */
    public function pro(bool $pro = true): static
    {
        $this->pro = $pro;

        return $this;
    }

    #[Override]
    public function emptyValue(): mixed
    {
        return ['cells' => [['']], 'headerRows' => 0, 'footerRows' => 0, 'columns' => [], 'rows' => [], 'merges' => []];
    }

    /** Grids copy between Legs grids, and nowhere else. */
    #[Override]
    public function getValueScope(): ?string
    {
        return parent::getValueScope() ?? 'legs:grid';
    }

    #[Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'cells' => Schemas::CELLS,
                'headerRows' => ['type' => 'integer', 'minimum' => 0],
                'footerRows' => ['type' => 'integer', 'minimum' => 0],
                'columns' => Schemas::COLUMNS,
                'rows' => Schemas::ROWS,
                'merges' => Schemas::MERGES,
            ],
            'required' => ['cells'],
        ];
    }

    /** @return array<string, mixed> */
    #[Override]
    public function props(mixed $value = null): array
    {
        return [
            'pro' => $this->pro,
            'labels' => self::labels(),
        ];
    }

    /**
     * The editor's strings, translated server-side: the Craft 6 CP has no `Craft.t()` for a
     * plugin's own category.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'toolbar' => t('Grid', category: 'legs'),
            'hint' => t('Tab / Enter move · paste a spreadsheet into any cell to fill the grid', category: 'legs'),
            'rowAbove' => t('Row above', category: 'legs'),
            'rowBelow' => t('Row below', category: 'legs'),
            'columnLeft' => t('Column left', category: 'legs'),
            'columnRight' => t('Column right', category: 'legs'),
            'deleteRow' => t('Delete row', category: 'legs'),
            'deleteColumn' => t('Delete column', category: 'legs'),
            'headerRow' => t('Header row', category: 'legs'),
            'footerRow' => t('Footer row', category: 'legs'),
            'transpose' => t('Transpose', category: 'legs'),
            'pasteData' => t('Paste data…', category: 'legs'),
            'pastePlaceholder' => t('Paste CSV or spreadsheet data here…', category: 'legs'),
            'replaceAll' => t('Replace the whole table', category: 'legs'),
            'undo' => t('Undo', category: 'legs'),
            'redo' => t('Redo', category: 'legs'),
            'cancel' => t('Cancel', category: 'legs'),
            'import' => t('Import', category: 'legs'),
        ];
    }
}
