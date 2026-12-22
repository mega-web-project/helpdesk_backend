<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'key',
        'name',
        'icon',
        'color',
        'grouping',
        'sort_order',
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}