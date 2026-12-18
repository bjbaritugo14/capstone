<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReliefFundingBudget extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'total_centavos' => 'integer',
            'reserve_value' => 'integer',
            'reserve_centavos' => 'integer',
            'prior_committed_centavos' => 'integer',
            'prior_released_centavos' => 'integer',
            'weights' => 'array',
        ];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ReliefFundingAllocation::class, 'budget_id');
    }

    public function isActive(): bool
    {
        $today = now('Asia/Manila')->toDateString();

        return $this->status === 'active'
            && $this->starts_on->toDateString() <= $today
            && $today <= $this->ends_on->toDateString();
    }
}
