<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReliefFundingAllocation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'assessment' => 'array',
            'verified_cost_centavos' => 'integer',
            'unmet_need_centavos' => 'integer',
            'amount_centavos' => 'integer',
        ];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(ReliefFundingBudget::class, 'budget_id');
    }
}
