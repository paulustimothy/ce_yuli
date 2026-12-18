<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class SupplierPolicy extends BaseOwnerPolicy
{
    public function delete(User $user, Model $model): bool
    {
        return $user->isOwner() && ! $model->stockIns()->exists();
    }
}
