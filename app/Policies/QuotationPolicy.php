<?php

namespace App\Policies;

use App\Models\Quotation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class QuotationPolicy extends DraftOnlyPolicy
{
    public function update(User $user, Model $model): bool
    {
        if (! $user->isOwner() || ! $model instanceof Quotation) {
            return false;
        }

        if ($model->status === 'draft') {
            return true;
        }

        return $model->status === 'terbit' && ! $model->hasActiveConversion();
    }
}
