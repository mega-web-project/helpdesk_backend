<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SlaTarget extends Model
{
    use HasFactory;

    protected $primaryKey = 'priority';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'priority',
        'response_minutes',
        'resolution_minutes',
    ];
}