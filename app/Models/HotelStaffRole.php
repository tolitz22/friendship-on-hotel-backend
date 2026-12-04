<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class HotelStaffRole extends Model
{
    protected $fillable = ['hotel_id', 'name', 'name_key', 'base_role', 'permissions', 'revision'];

    protected function casts(): array
    {
        return ['permissions'=>'array', 'revision'=>'integer'];
    }
}
