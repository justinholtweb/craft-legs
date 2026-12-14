<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Gql\Types;

use GraphQL\Type\Definition\Type;
use JustinHoltWeb\Legs\Models\Edition;
use JustinHoltWeb\Legs\Models\RenderOptions;
use JustinHoltWeb\Legs\Models\TableData;
use JustinHoltWeb\Legs\Plugin;
use JustinHoltWeb\Legs\Services\Renderer;
use Stringable;

/**
 * The three fields a library table and an inline field table share — `grid`, `options` and
 * `html` — defined once, so the two GraphQL types answer the same question the same way, just as
 * `.render()`, `.data` and `.options` do in Twig.
 */
class Presentation
{
    /** @return array<string, array<string, mixed>> */
    public static function fieldDefinitions(): array
    {
        return [
            'grid' => [
                'name' => 'grid',
                'type' => Type::nonNull(GridType::getType()),
                'description' => 'The grid, laid out the way the renderer lays it out: header, body and footer rows, visible columns, merges as spans.',
            ],
            'options' => [
                'name' => 'options',
                'type' => Type::nonNull(OptionsType::getType()),
                'description' => 'The presentation options in force on this site’s edition.',
            ],
            'html' => [
                'name' => 'html',
                'type' => Type::nonNull(Type::string()),
                'args' => [
                    'options' => [
                        'name' => 'options',
                        'type' => Type::string(),
                        'description' => 'Per-call presentation overrides in embed syntax, e.g. `compact,perPage=10,!striped`.',
                    ],
                ],
                'description' => 'The table rendered by the site’s table template. Bring Legs’ CSS and runtime yourself if you want them.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  callable(array<string, mixed>): Stringable  $render  Renders with per-call overrides.
     */
    public static function resolve(string $fieldName, TableData $data, RenderOptions $options, array $arguments, callable $render): mixed
    {
        return match ($fieldName) {
            'grid' => app(Renderer::class)->describe($data, $options),
            'options' => Edition::applyTo($options, Plugin::getInstance()->isPro()),
            'html' => (string) $render(RenderOptions::parseEmbedOptions((string) ($arguments['options'] ?? ''))),
            default => null,
        };
    }
}
