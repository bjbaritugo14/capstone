<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReliefFundingBatch extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['overrides' => 'array', 'snapshot' => 'array', 'approved_at' => 'datetime'];
    }
}
