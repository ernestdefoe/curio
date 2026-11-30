<?php

namespace Ernestdefoe\Curio\Search;

use Ernestdefoe\Curio\Item;
use Flarum\Search\Database\AbstractSearcher;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

class ItemSearcher extends AbstractSearcher
{
    /** Sorts where an empty value goes last either way ("Highest rated" ends with the unrated ones): sort => column. */
    private const NULLS_LAST = ['rating' => 'rating', 'year' => 'year', 'progressChangedAt' => 'progress_changed_at'];

    /** @return Builder<Item> */
    public function getQuery(User $actor): Builder
    {
        return Item::query()->select('curio_items.*')->whereVisibleTo($actor);
    }

    /**
     * PostgreSQL sorts NULL first when descending, the others when ascending:
     * an explicit "is null" first makes every database agree.
     */
    protected function applySort(DatabaseSearchState $state, ?array $sort = null, bool $sortIsDefault = false): void
    {
        $query = $state->getQuery();

        foreach (is_array($sort) && ! $sortIsDefault ? array_keys($sort) : [] as $field) {
            if (isset(self::NULLS_LAST[$field])) {
                $query->orderByRaw($query->getQuery()->getGrammar()->wrap('curio_items.'.self::NULLS_LAST[$field]).' is null');
            }
        }

        parent::applySort($state, $sort, $sortIsDefault);
    }
}
