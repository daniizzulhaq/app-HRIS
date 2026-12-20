<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['birth_date' => 'date', 'joined_at' => 'date', 'ended_at' => 'date'];
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function position()
    {
        return $this->belongsTo(Position::class);
    }

    public function manager()
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    public function compensation()
    {
        return $this->hasOne(Compensation::class);
    }
}
