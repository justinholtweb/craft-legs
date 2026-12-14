<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Gql\Resolvers;

use BadMethodCallException;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Gql\Resolvers\ElementResolver;
use JustinHoltWeb\Legs\Elements\Queries\TableQuery;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Gql\Scope;
use Override;

/**
 * Resolves `legsTables`, `legsTable` and `legsTableCount`, scoped to what the schema may read.
 *
 * Whatever the arguments say, three things are fixed: only granted tables, only live ones (the
 * element and its site row enabled, never the trash), and nothing that is not a table's own
 * content — the element-query criteria behind a query-backed table never leave the server.
 */
class TableResolver extends ElementResolver
{
    #[Override]
    public static function prepareQuery(mixed $source, array $arguments, ?string $fieldName = null): mixed
    {
        if (! Scope::canReadAny()) {
            return ElementCollection::empty();
        }

        $query = $source === null ? Table::find() : $source->$fieldName;

        if (! $query instanceof ElementQueryInterface) {
            return $query;
        }

        foreach ($arguments as $key => $value) {
            try {
                $query->$key($value);
            } catch (BadMethodCallException $e) {
                if ($value !== null) {
                    throw $e;
                }
            }
        }

        $uids = Scope::grantedUids();

        if ($uids !== null) {
            if ($uids === []) {
                return ElementCollection::empty();
            }

            $query->whereIn('elements.uid', $uids);
        }

        // Set after the arguments, so a schema that may see inactive elements still cannot ask
        // for a disabled or trashed table: `status` means nothing to an element without
        // statuses, and `trashed` would otherwise open the bin.
        if ($query instanceof TableQuery) {
            $query->trashed(false);
            $query->where('elements.enabled', true)->where('elements_sites.enabled', true);
        }

        return $query;
    }
}
