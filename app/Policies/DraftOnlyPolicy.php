<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class DraftOnlyPolicy extends BaseOwnerPolicy
{
    public function update(User $user, Model $model): bool
    {
        return $user->isOwner() && ($model->status ?? null) === 'draft';
    }

    public function delete(User $user, Model $model): bool
    {
        return $user->isOwner() && ($model->status ?? null) === 'draft';
    }
}
