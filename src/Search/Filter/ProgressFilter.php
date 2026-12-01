<?php

namespace ErnestDefoe\Curio\Search\Filter;

use ErnestDefoe\Curio\Collection;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Search\ValidateFilterTrait;

/**
 * @implements FilterInterface<DatabaseSearchState>
 */
class ProgressFilter implements FilterInterface
{
    use ValidateFilterTrait;

    public function getFilterKey(): string
    {
        return 'progress';
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        /** @var DatabaseSearchState $state */
        $progress = $this->asString($value);
        // Only where the item's type tracks progress: a type switched off later keeps its items' old values.
        $state->getQuery()->where('curio_items.progress', $negate ? '!=' : '=', $progress)
            ->whereIn('curio_items.collection_id', Collection::query()
                ->join('curio_types', 'curio_types.id', '=', 'curio_collections.type_id')
                ->where('curio_types.progress', true)
                ->select('curio_collections.id'));
    }
}
