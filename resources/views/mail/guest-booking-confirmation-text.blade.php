{{ $c['hotelName'] }}
YOUR BOOKING IS CONFIRMED
Reference: {{ $c['reference'] }}
Room: {{ $c['roomType'] }}
Check-in: {{ $c['checkIn'] }} at {{ $c['checkInTime'] }}
Check-out: {{ $c['checkOut'] }} at {{ $c['checkOutTime'] }}
Guests: {{ $c['adults'] }} adult(s), {{ $c['children'] }} child(ren)
@php
$money = fn($n) => $c['currency'].' '.number_format($n/100,2);
@endphp
Payment summary at confirmation
Room total: {{ $money($c['roomTotalMinor']) }}
Verified online advance: {{ $money($c['advanceMinor']) }}
Remaining room charges: {{ $money($c['remainingRoomMinor']) }}
Security deposit at check-in: {{ $money($c['securityDepositMinor']) }}
Due at hotel: {{ $money($c['dueAtHotelMinor']) }}

{{ $c['instructions'] }}

Contact the hotel: {{ $c['contactEmail'] }} {{ $c['contactPhone'] }}
{{ $c['address'] }}

This is a booking confirmation, not a tax invoice or proof of later payment.
Contact the hotel for changes or cancellation. If you did not make this booking, contact the hotel.
