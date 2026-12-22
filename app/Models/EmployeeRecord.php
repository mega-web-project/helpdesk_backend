<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class EmployeeRecord extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'email', 'credential', 'status'];

    protected function casts(): array
    {
        return [
            'credential' => 'encrypted',
        ];
    }

    public $incrementing = false;

    protected $keyType = 'string';
}
