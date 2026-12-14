<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Gql\Arguments;

use CraftCms\Cms\Gql\Arguments\ElementArguments;
use JustinHoltWeb\Legs\Elements\Table;
use Override;

/**
 * Arguments for `legsTables`, `legsTable` and `legsTableCount`: Craft's element arguments plus
 * the ones the table query declares — `handle` and `source`.
 */
class TableArguments extends ElementArguments
{
    #[Override]
    protected static function elementType(): string
    {
        return Table::class;
    }
}
