<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollPeriod extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['policy_snapshot' => 'array', 'attendance_validated_at' => 'datetime', 'approved_at' => 'datetime', 'paid_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function items()
    {
        return $this->hasMany(PayrollItem::class);
    }
}
