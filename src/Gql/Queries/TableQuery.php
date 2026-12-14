<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Gql\Queries;

use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Queries\Query;
use GraphQL\Type\Definition\Type;
use JustinHoltWeb\Legs\Gql\Arguments\TableArguments;
use JustinHoltWeb\Legs\Gql\Interfaces\TableInterface;
use JustinHoltWeb\Legs\Gql\Resolvers\TableResolver;
use JustinHoltWeb\Legs\Gql\Scope;
use Override;

/**
 * The GraphQL queries Legs registers, prefixed `legs` so they cannot collide with anybody
 * else's `tables`.
 */
class TableQuery extends Query
{
    #[Override]
    public static function getQueries(bool $checkToken = true): array
    {
        if ($checkToken && ! Scope::canReadAny()) {
            return [];
        }

        return [
            'legsTables' => [
                'type' => Type::listOf(TableInterface::getType()),
                'args' => TableArguments::getArguments(),
                'resolve' => TableResolver::class.'::resolve',
                'description' => 'This query is used to query for Legs tables.',
                'complexity' => GqlHelper::relatedArgumentComplexity(),
            ],
            'legsTableCount' => [
                'type' => Type::nonNull(Type::int()),
                'args' => TableArguments::getArguments(),
                'resolve' => TableResolver::class.'::resolveCount',
                'description' => 'This query is used to return the number of Legs tables.',
                'complexity' => GqlHelper::relatedArgumentComplexity(),
            ],
            'legsTable' => [
                'type' => TableInterface::getType(),
                'args' => TableArguments::getArguments(),
                'resolve' => TableResolver::class.'::resolveOne',
                'description' => 'This query is used to query for a single Legs table, usually by `handle`.',
                'complexity' => GqlHelper::relatedArgumentComplexity(),
            ],
        ];
    }
}
