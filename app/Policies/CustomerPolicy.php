<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CustomerPolicy extends BaseOwnerPolicy
{
    public function delete(User $user, Model $model): bool
    {
        return $user->isOwner()
            && ! $model->invoices()->exists()
            && ! $model->deliveryNotes()->exists()
            && ! $model->quotations()->exists();
    }
}
