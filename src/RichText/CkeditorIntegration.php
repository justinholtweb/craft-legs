<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\RichText;

use CraftCms\Ckeditor\Data\CkeditorPackage;
use CraftCms\Ckeditor\Events\HtmlSanitizerConfigResolving;
use CraftCms\Ckeditor\Support\CkeditorAssets;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Legs\Plugin;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Teaches CKEditor how to insert a Legs embed.
 *
 * Editing only. What it writes is `<div class="legs-embed" data-legs-handle="prices">
 * {legs:prices:render}</div>`, and the ref tag inside is what renders — Craft parses ref tags over
 * CKEditor content on its own — so this integration can be absent, broken or switched off and
 * existing embeds keep working.
 *
 * Two parts, both no-ops without CKEditor 6 installed:
 *
 * - a CKEditor package: an import-map entry for `resources/modules/ckeditor-legs.js`, its plugin
 *   and its `legsTable` toolbar item, which then appears in every CKEditor field's toolbar
 *   settings. Registered from `boot()`: CKEditor writes the import map once all plugins have
 *   booted, so anything registered by then is included.
 * - the HTML sanitizer, which CKEditor 6 runs on save in place of Craft 5's HTML Purifier: it is
 *   told that `data-legs-*` belong on a `div`. Without it the embed would lose the attribute the
 *   editor recognises it by on every save, and come back as raw braces.
 */
class CkeditorIntegration
{
    public const string PACKAGE = '@justinholtweb/ckeditor5-legs';

    public const string PLUGIN_NAME = 'LegsTable';

    public const string TOOLBAR_ITEM = 'legsTable';

    public const array EMBED_ATTRIBUTES = ['data-legs-handle', 'data-legs-label', 'data-legs-options'];

    public static function available(): bool
    {
        return class_exists(CkeditorAssets::class) && class_exists(CkeditorPackage::class);
    }

    public function boot(): void
    {
        if (! self::available()) {
            return;
        }

        try {
            app(CkeditorAssets::class)->registerPackage($this->package());
        } catch (Throwable $e) {
            // Never at the cost of the editor: without the package, the field just has no button.
            Log::warning('Legs couldn’t register the CKEditor table button: '.$e->getMessage());
        }

        Event::listen(HtmlSanitizerConfigResolving::class, function (HtmlSanitizerConfigResolving $event): void {
            $event->config = self::allowEmbedMarkup($event->config);
        });
    }

    public function package(): CkeditorPackage
    {
        $plugin = Plugin::getInstance();

        // The label rides on the URL: the module carries no dictionary, and the CKEditor CP has no
        // `Craft.t()` for a plugin's own category.
        $url = $plugin->moduleUrl('ckeditor-legs.js').'&label='.rawurlencode(t('Table', category: 'legs'));

        return new CkeditorPackage(
            namespace: self::PACKAGE,
            url: $url,
            pluginNames: [self::PLUGIN_NAME],
            toolbarItems: [self::TOOLBAR_ITEM],
        );
    }

    public static function allowEmbedMarkup(HtmlSanitizerConfig $config): HtmlSanitizerConfig
    {
        if (! isset($config->getAllowedElements()['div'])) {
            $config = $config->allowElement('div', ['class']);
        }

        $config = $config->allowAttribute('class', ['div']);

        foreach (self::EMBED_ATTRIBUTES as $attribute) {
            $config = $config->allowAttribute($attribute, ['div']);
        }

        return $config;
    }
}
