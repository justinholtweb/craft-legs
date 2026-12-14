<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Gql\Types;

use CraftCms\Cms\Gql\Types\Elements\Element;
use GraphQL\Type\Definition\ResolveInfo;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Gql\Resolvers\TableResolver;
use Override;

/**
 * The GraphQL object type for library tables.
 */
class TableType extends Element
{
    #[Override]
    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        /** @var Table $source */
        return match ($resolveInfo->fieldName) {
            'grid', 'options', 'html' => Presentation::resolve(
                $resolveInfo->fieldName,
                $source->getData(),
                $source->getOptions(),
                $arguments,
                fn (array $overrides) => $source->render($overrides),
            ),
            'translatable' => $source->getIsTranslatable(),
            // Off the loaded grid, not the denormalised counts, so a translated table reports
            // this site's shape — the same choice the element index makes.
            'rowCount' => $source->getData()->getRowCount(),
            'colCount' => $source->getData()->getColCount(),
            'embedCode' => $source->getEmbedCode(),
            default => parent::resolve($source, $arguments, $context, $resolveInfo),
        };
    }

    #[Override]
    protected static function elementResolverClass(): ?string
    {
        return TableResolver::class;
    }
}
