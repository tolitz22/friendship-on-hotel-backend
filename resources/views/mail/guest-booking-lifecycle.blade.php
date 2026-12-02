<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;background:#f3f5f4;color:#26332e;font-family:Arial,sans-serif"><table role="presentation" width="100%" cellpadding="12"><tr><td align="center"><table role="presentation" width="100%" style="max-width:580px;background:white;border-radius:12px" cellpadding="24">
<tr><td style="background:#174b3c;color:white"><div>{{ $c['hotelName'] }}</div><h1 style="font-size:24px">{{ $heading }}</h1><div>{{ $c['reference'] }}</div></td></tr><tr><td>
@if($c['kind']==='rejected')<p>Your request was not accepted. No reservation was confirmed through this request.</p>
@elseif($c['kind']==='cancel_requested')<p>The hotel received your cancellation request. Your reservation is not cancelled yet. Please wait for confirmation from the hotel. No refund has been initiated by this request.</p>
@elseif($c['kind']==='cancel_declined')<p>The hotel did not approve your cancellation request. Your reservation remains confirmed. Please contact the hotel for assistance.</p>
@elseif($c['kind']==='cancelled')<p>Your reservation has been cancelled. This message does not confirm a refund.</p>
@elseif($c['kind']==='amended')<p>Your reservation dates have been updated. Please review your new dates below. Contact the hotel for any updated charges.</p>
@else<p>The hotel has verified refund disbursement evidence for {{ $c['currency'] }} {{ number_format($c['amountMinor']/100,2) }}. This is not a guarantee that funds have arrived in your account.</p>@endif
@if($c['kind']!=='refund_verified')<p>Check-in: {{ $c['checkIn'] }}<br>Check-out: {{ $c['checkOut'] }}</p>@endif
<p>Contact the hotel if you have questions or did not request this booking.<br>{{ $c['contactEmail'] }}<br>{{ $c['contactPhone'] }}</p></td></tr></table></td></tr></table></body></html>