<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HotelMembership extends Model
{
    protected $fillable = ['hotel_id', 'user_id', 'role', 'is_active', 'permission_overrides', 'custom_role_id', 'is_owner'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_owner' => 'boolean', 'permission_overrides' => 'array'];
    }

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
