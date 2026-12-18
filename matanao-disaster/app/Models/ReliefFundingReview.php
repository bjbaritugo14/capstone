<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReliefFundingReview extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'confirmed_distinct_from' => 'array',
            'deferred_budgets' => 'array',
            'verified_cost_centavos' => 'integer',
            'prior_assistance_centavos' => 'integer',
            'original_recommendation' => 'array',
        ];
    }
}
