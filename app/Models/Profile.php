<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Profile extends Model
{
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'user_id',
        'full_name',
        'email',
        'job_title',
        'phone',
        'department_id',
        'avatar_path',
        'location',
    ];

    protected $hidden = [
        'avatar_path',
    ];

    protected $appends = [
        'avatar_url',
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    protected function avatarUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->avatar_path ? Storage::disk('s3')->url($this->avatar_path) : null,
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
