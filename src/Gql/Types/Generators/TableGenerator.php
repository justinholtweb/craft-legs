<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Gql\Types\Generators;

use CraftCms\Cms\Gql\Contracts\GeneratorInterface;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\Types\Generators\Generator;
use CraftCms\Cms\Support\Facades\Gql;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Gql\Interfaces\TableInterface;
use JustinHoltWeb\Legs\Gql\Scope;
use JustinHoltWeb\Legs\Gql\Types\TableType;

/**
 * Generates `LegsTable`, the one table type — and only for a schema that can read a table.
 */
class TableGenerator extends Generator implements GeneratorInterface
{
    public static function generateTypes(mixed $context = null): array
    {
        if (! Scope::canReadAny()) {
            return [];
        }

        $typeName = Table::GQL_TYPE_NAME;

        $type = GqlEntityRegistry::getOrCreate($typeName, fn () => new TableType([
            'name' => $typeName,
            'interfaces' => [TableInterface::getType()],
            'fields' => fn () => Gql::prepareFieldDefinitions(TableInterface::getFieldDefinitions(), $typeName),
        ]));

        return [$typeName => $type];
    }
}
