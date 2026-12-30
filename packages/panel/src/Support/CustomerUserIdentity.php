<?php

namespace Lunar\Panel\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Selects and searches the storefront accounts linked to a panel customer.
 * Applications with a different user schema can replace this container binding.
 */
class CustomerUserIdentity
{
    public function selectForDisplay(BelongsToMany $users, bool $includeName = false): void
    {
        $user = $users->getRelated();
        $columns = [$user->getQualifiedKeyName(), $user->qualifyColumn('email')];

        if ($includeName) {
            $columns[] = $user->qualifyColumn('name');
        }

        $users->select($columns);
    }

    public function whereEmailLike(Builder $users, string $pattern): void
    {
        $users->where($users->qualifyColumn('email'), 'like', $pattern);
    }

    public function email(?Model $user): ?string
    {
        return $user?->email;
    }
}
