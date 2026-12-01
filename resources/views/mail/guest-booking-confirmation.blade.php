<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Booking confirmed</title></head>
<body style="margin:0;background:#f3f5f4;font-family:Arial,sans-serif;color:#26332e">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px">
<table role="presentation" width="100%" style="max-width:580px;background:#fff;border:1px solid #dce4e0;border-radius:12px" cellpadding="0" cellspacing="0">
<tr><td style="padding:28px;background:#174b3c;color:#fff;border-radius:12px 12px 0 0"><div style="font-size:14px;letter-spacing:1px">{{ $c['hotelName'] }}</div><h1 style="font-size:26px;margin:12px 0 4px">Your booking is confirmed</h1><div>Reference: {{ $c['reference'] }}</div></td></tr>
<tr><td style="padding:28px"><p style="line-height:1.5;margin-top:0">We look forward to welcoming you. Please keep this confirmation for your arrival.</p>
<table role="presentation" width="100%" cellpadding="8" cellspacing="0" style="background:#f5f8f6;border-radius:8px">
<tr><td>Room</td><td align="right"><strong>{{ $c['roomType'] }}</strong></td></tr>
<tr><td>Check-in</td><td align="right">{{ $c['checkIn'] }} · {{ $c['checkInTime'] }}</td></tr>
<tr><td>Check-out</td><td align="right">{{ $c['checkOut'] }} · {{ $c['checkOutTime'] }}</td></tr>
<tr><td>Guests</td><td align="right">{{ $c['adults'] }} adult(s), {{ $c['children'] }} child(ren)</td></tr>
</table>
@php
$money = fn($n) => $c['currency'].' '.number_format($n/100,2);
@endphp
<h2 style="font-size:17px;margin-top:24px">Payment summary at confirmation</h2>
<table role="presentation" width="100%" cellpadding="6" cellspacing="0">
<tr><td>Room total (including applicable taxes)</td><td align="right">{{ $money($c['roomTotalMinor']) }}</td></tr>
<tr><td>Verified online advance</td><td align="right">{{ $money($c['advanceMinor']) }}</td></tr>
<tr><td>Remaining room charges</td><td align="right">{{ $money($c['remainingRoomMinor']) }}</td></tr>
<tr><td>Security deposit at check-in (separate)</td><td align="right">{{ $money($c['securityDepositMinor']) }}</td></tr>
<tr style="background:#e9f1ed"><td><strong>Due at hotel at confirmation</strong></td><td align="right"><strong>{{ $money($c['dueAtHotelMinor']) }}</strong></td></tr>
</table><p style="font-size:12px;color:#53665b">This is a booking confirmation, not a tax invoice or proof of later payment. Changes after confirmation may affect your balance.</p>
@if($c['instructions']!=='')<h2 style="font-size:17px">Arrival instructions</h2><p style="white-space:pre-line;line-height:1.5">{{ $c['instructions'] }}</p>@endif
<h2 style="font-size:17px">Contact the hotel</h2><p style="line-height:1.6">{{ $c['hotelName'] }}<br>{{ $c['address'] }}<br>{{ $c['contactPhone'] }}<br>{{ $c['contactEmail'] }}</p><p style="font-size:12px;color:#53665b">For changes or cancellation, contact the hotel with your booking reference. If you did not make this booking, contact the hotel.</p></td></tr></table></td></tr></table></body></html>
