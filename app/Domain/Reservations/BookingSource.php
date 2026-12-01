<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

final class BookingSource
{
    public const STAFF = ['direct', 'walk_in', 'phone', 'email', 'facebook', 'agoda', 'booking_com', 'airbnb', 'other'];

    public const ALL = [...self::STAFF, 'website', 'unknown'];
}
