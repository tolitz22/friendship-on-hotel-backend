<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Room extends Model
{
    protected $fillable = ['hotel_id', 'room_type_id', 'number', 'floor_number', 'notes', 'area_sqm', 'color', 'bed_naming_strategy', 'bed_names'];

    protected $casts = [
        'area_sqm' => 'decimal:2',
        'bed_names' => 'array',
    ];

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }
}
