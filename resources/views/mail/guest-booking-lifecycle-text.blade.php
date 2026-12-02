{{ $c['hotelName'] }}
{{ $heading }}
{{ $c['reference'] }}
@if($c['kind']==='rejected')
No reservation was confirmed through this request.
@elseif($c['kind']==='cancelled')
This message does not confirm a refund.
@elseif($c['kind']==='amended')
Contact the hotel for updated charges.
@else
Verified refund disbursement evidence: {{ $c['currency'] }} {{ number_format($c['amountMinor']/100,2) }}. This does not guarantee arrival of funds.
@endif
@if($c['kind']!=='refund_verified')
Check-in: {{ $c['checkIn'] }}
Check-out: {{ $c['checkOut'] }}
@endif
Contact the hotel: {{ $c['contactEmail'] }} {{ $c['contactPhone'] }}
