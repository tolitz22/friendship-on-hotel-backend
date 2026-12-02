<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\BookingTaxChargeActivation;
use App\Services\PlatformHotelAccess;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class WebsiteMultiRoomService
{
    public function __construct(
        private PublicBookingCatalogService $catalog,
        private OnlineBookingPolicyService $policies,
        private WebsiteInventoryService $inventory,
        private ReservationBookingService $bookings,
    ) {}

    public static function enabled(Hotel $hotel): bool
    {
        return (bool) config('booking.multi_room_enabled', false)
            && in_array((string) $hotel->id, array_map('trim', explode(',', (string) config('booking.multi_room_hotel_ids', ''))), true);
    }

    private function gate(Hotel $hotel, bool $prepaid = false): void
    {
        abort_unless(self::enabled($hotel) && config('booking.public_holds_enabled', false)
            && config('booking.public_reservations_enabled', false), 404);
        $slug = DB::table('hotel_public_profiles')->where('hotel_id', $hotel->id)->value('slug');
        abort_unless(is_string($slug) && (int) $this->catalog->resolve($slug)->id === (int) $hotel->id, 404);
        PlatformHotelAccess::requireNewBooking($hotel);
        $policy = $this->policies->current($hotel);
        if ($prepaid) {
            \App\Services\Finance\MultiRoomLiveReceiptService::assertConversionEnabled($hotel);
            abort_unless($policy['confirmationMode']==='manual' && $policy['paymentMode']!=='pay_at_hotel',409,'Manual online collection is required.');
        } else {
            abort_unless($policy['confirmationMode'] === 'manual' && $policy['paymentMode'] !== 'online_required',
                409, 'Multi-room pilot requires manual confirmation and pay-at-hotel collection.');
        }
        $tax = app(BookingTaxChargeActivation::class);
        abort_unless(config('booking.dynamic_pricing_enabled', false) && $tax->requested((int) $hotel->id) && $tax->ready(),
            409, 'Tax-aware website booking is not ready.');
    }

    private function lockTypes(Hotel $hotel, array $rooms): void
    {
        $ids = array_unique(array_map(fn ($room) => (int) $room['roomTypeId'], $rooms));
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            DB::table('room_types')->where('hotel_id', $hotel->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        }
    }

    private function calculate(Hotel $hotel, array $input, bool $prepaid = false): array
    {
        $this->lockTypes($hotel, $input['rooms']);
        $stay = new StayPeriod($input['checkIn'], $input['checkOut']);
        $length = $stay->nights();
        abort_unless($length >= 1 && $length <= 31, 422, 'Unsupported stay length.');
        $counts = array_count_values(array_map(fn ($room) => (int) $room['roomTypeId'], $input['rooms']));
        foreach ($counts as $type => $quantity) {
            $days = $this->inventory->calendar($hotel, (int) $type, $stay->arrival,
                \Carbon\CarbonImmutable::parse($stay->departure)->subDay()->toDateString())['days'];
            abort_unless(collect($days)->every(fn ($day) => $day['websiteRemaining'] >= $quantity),
                409, 'Not enough online inventory for every requested room.');
        }
        $lines = [];
        $roomTotal = $security = $advance = 0;
        foreach ($input['rooms'] as $room) {
            // Child tokens are staff-preview purpose and never leave the outer
            // encrypted cart token; no child can be checked out individually.
            $quote = $this->catalog->quote($hotel, [
                'roomTypeId' => $room['roomTypeId'], 'adults' => $room['adults'], 'children' => $room['children'],
                'checkIn' => $stay->arrival, 'checkOut' => $stay->departure, 'paymentChoice' => $prepaid?'online':'hotel',
            ], true);
            abort_unless(($prepaid || $quote['advanceMinor'] === 0) && $quote['currency'] === 'PHP'
                && $quote['confirmationMode'] === 'manual', 409, 'Multi-room payment or confirmation mode is unsupported.');
            $snapshot = json_decode(Crypt::decryptString($quote['quoteToken']), true, 512, JSON_THROW_ON_ERROR);
            unset($snapshot['expiresAt'], $snapshot['quote']['expiresAt']);
            $lines[] = $snapshot;
            $roomTotal += $quote['roomTotalMinor'];
            $security += $quote['securityDepositMinor'];
            $advance += $quote['advanceMinor'];
        }
        abort_unless($roomTotal > 0 && $roomTotal + $security <= 1000000000000, 422, 'Cart exceeds supported amount.');
        return ['purpose' => 'website_multi_room', 'version' => 1, 'hotelId' => (string) $hotel->id,
            'checkIn' => $stay->arrival, 'checkOut' => $stay->departure,
            'rooms' => $lines, 'roomTotalMinor' => $roomTotal, 'securityDepositMinor' => $security,
            'dueAtHotelMinor' => $roomTotal + $security - $advance,
            ...($prepaid?['paymentChoice'=>'online','advanceMinor'=>$advance]:[])];

    }

    private function publicQuote(array $cart): array
    {
        return ['checkIn' => $cart['checkIn'], 'checkOut' => $cart['checkOut'], 'currency' => 'PHP',
            'roomTotalMinor' => $cart['roomTotalMinor'], 'securityDepositMinor' => $cart['securityDepositMinor'],
            'advanceMinor' => $cart['advanceMinor']??0, 'dueAtHotelMinor' => $cart['dueAtHotelMinor'],
            'rooms' => array_map(fn ($line) => array_intersect_key($line['quote'], array_flip([
                'roomTypeId', 'roomName', 'adults', 'children', 'roomBaseMinor', 'taxMinor', 'roomTotalMinor', 'securityDepositMinor', 'advanceMinor',
            ])), $cart['rooms']), 'paymentChoice' => $cart['paymentChoice']??'hotel', 'confirmationMode' => 'manual'];
    }

    public function quote(string $slug, array $input): array
    {
        $hotel = $this->catalog->resolve($slug);
        return DB::transaction(function () use ($hotel, $input): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $this->gate($hotel);
            $cart = $this->calculate($hotel, $input);
            $expires = now()->addMinutes(10);
            return [...$this->publicQuote($cart), 'inventoryHeld' => false, 'advisoryOnly' => true,
                'expiresAt' => $expires->toIso8601String(),
                'quoteToken' => Crypt::encryptString(json_encode([...$cart, 'expiresAt' => $expires->getTimestamp()], JSON_THROW_ON_ERROR))];
        }, 3);
    }

    private function input(array $cart): array
    {
        return ['checkIn' => $cart['checkIn'], 'checkOut' => $cart['checkOut'],
            'rooms' => array_map(fn ($line) => array_intersect_key($line['quote'], array_flip(['roomTypeId','adults','children'])), $cart['rooms'])];
    }

    private function canonical(array $value): array
    {
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        foreach ($value as $key => $part) if (is_array($part)) $value[$key] = $this->canonical($part);
        return $value;
    }

    private function assertCurrent(Hotel $hotel, array $cart, bool $prepaid = false): void
    {
        $fresh = $this->calculate($hotel, $this->input($cart),$prepaid);
        unset($cart['expiresAt']);
        abort_unless($this->canonical($cart) === $this->canonical($fresh), 409, 'Cart terms changed. Request a new quote.');
    }

    public static function activeRooms(int $hotelId): int
    {
        return DB::table('website_multi_room_lines as l')->join('website_multi_room_checkouts as c', 'c.id', '=', 'l.checkout_id')
            ->where('c.hotel_id', $hotelId)->whereIn('c.status', ['held','pending'])->where('c.expires_at', '>', now())->count();
    }

    public function hold(string $slug, string $token, string $secret): array
    {
        $hotel = $this->catalog->resolve($slug);
        return DB::transaction(function () use ($hotel, $token, $secret): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $this->gate($hotel);
            $secretHash = hash('sha256', $secret);
            $hash = hash('sha256', $token);
            $previous = DB::table('website_multi_room_checkouts')->where('hotel_id', $hotel->id)->where('secret_hash', $secretHash)->first();
            if ($previous !== null) {
                abort_unless($previous->payment_choice==='hotel' && hash_equals($previous->quote_hash, $hash), 409, 'Checkout key already used for another cart.');
                return [...$this->present($previous), 'idempotentReplay' => true];
            }
            abort_if(DB::table('website_multi_room_checkouts')->where('hotel_id', $hotel->id)->where('quote_hash', $hash)->exists(), 409, 'Cart already used.');
            try {
                $cart = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(422, 'Invalid cart quote.');
            }
            abort_unless(is_array($cart) && ($cart['purpose'] ?? null) === 'website_multi_room'
                && !isset($cart['paymentChoice']) && ($cart['version'] ?? null) === 1 && ($cart['hotelId'] ?? null) === (string) $hotel->id
                && count($cart['rooms'] ?? []) >= 2 && count($cart['rooms']) <= 4, 422, 'Invalid cart quote.');
            abort_unless(($cart['expiresAt'] ?? 0) > now()->getTimestamp(), 409, 'Cart quote expired.');
            $this->assertCurrent($hotel, $cart);
            $single = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('status', 'held')->where('expires_at', '>', now())->count();
            abort_if($single + self::activeRooms((int) $hotel->id) + count($cart['rooms']) > 10, 429, 'Too many active online room holds.');
            abort_unless($cart['expiresAt'] > now()->getTimestamp(), 409, 'Cart quote expired.');
            $id = (string) Str::uuid();
            unset($cart['expiresAt']);
            DB::table('website_multi_room_checkouts')->insert([
                'id' => $id, 'hotel_id' => $hotel->id, 'check_in' => $cart['checkIn'], 'check_out' => $cart['checkOut'],
                'status' => 'held', 'expires_at' => now()->addMinutes($this->policies->current($hotel)['paymentHoldMinutes']),
                'secret_hash' => $secretHash, 'quote_hash' => $hash, 'quote_snapshot' => json_encode($cart, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($cart['rooms'] as $index => $line) {
                DB::table('website_multi_room_lines')->insert(['checkout_id' => $id,
                    'room_type_id' => $line['quote']['roomTypeId'], 'position' => $index + 1]);
            }
            return [...$this->present($this->row($hotel, $id)), 'idempotentReplay' => false];
        }, 3);
    }

    private function row(Hotel $hotel, string $id, ?string $secret = null, bool $prepaid = false): object
    {
        $row = DB::table('website_multi_room_checkouts')->where('hotel_id', $hotel->id)->where('id', $id)->where('payment_choice',$prepaid?'online':'hotel')->lockForUpdate()->first();
        abort_unless($row !== null && ($secret === null || hash_equals($row->secret_hash, hash('sha256', $secret))), 404);
        return $row;
    }

    private function cart(object $row): array
    {
        return json_decode($row->quote_snapshot, true, 512, JSON_THROW_ON_ERROR);
    }

    private function status(object $row): string
    {
        return in_array($row->status, ['held','pending'], true) && $row->expires_at <= now()->toDateTimeString() ? 'expired' : $row->status;
    }

    private function present(object $row): array
    {
        $group = $row->group_reservation_id === null ? null : DB::table('group_reservations')->where('hotel_id', $row->hotel_id)->where('id', $row->group_reservation_id)->first();
        return ['id' => $row->id, 'status' => $this->status($row), ...$this->publicQuote($this->cart($row)),
            'expiresAt' => \Carbon\CarbonImmutable::parse($row->expires_at, config('app.timezone', 'UTC'))->toIso8601String(),
            'groupReference' => $group?->reference, 'inventoryHeld' => in_array($this->status($row), ['held','pending'], true)];
    }

    private function hotelForExisting(string $slug): Hotel
    {
        $id = DB::table('hotel_public_profiles')->where('slug', $slug)->value('hotel_id');
        abort_unless($id !== null, 404);
        return Hotel::findOrFail($id);
    }

    public function access(string $slug, string $id, string $secret, bool $release): array
    {
        $hotel = $this->hotelForExisting($slug);
        return DB::transaction(function () use ($hotel, $id, $secret, $release): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $row = $this->row($hotel, $id, $secret);
            if ($release && in_array($row->status, ['held','pending'], true)) {
                $this->lockTypes($hotel, $this->input($this->cart($row))['rooms']);
                DB::table('website_multi_room_checkouts')->where('id', $id)->update([
                    'status' => $this->status($row) === 'expired' ? 'expired' : 'released', 'guest_payload' => null, 'updated_at' => now(),
                ]);
                $row = $this->row($hotel, $id);
            }
            return $this->present($row);
        }, 3);
    }

    public function submit(string $slug, string $id, string $secret, array $guest): array
    {
        $hotel = $this->hotelForExisting($slug);
        return DB::transaction(function () use ($hotel, $id, $secret, $guest): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $row = $this->row($hotel, $id, $secret);
            $fingerprint = hash_hmac('sha256', json_encode($this->canonical($guest), JSON_THROW_ON_ERROR), (string) config('app.key'));
            if ($row->guest_fingerprint !== null) {
                abort_unless(hash_equals($row->guest_fingerprint, $fingerprint), 409, 'Checkout already submitted with different guest details.');
                return [...$this->present($row), 'idempotentReplay' => true];
            }
            $this->gate($hotel);
            abort_unless($this->status($row) === 'held', 409, 'Checkout no longer active.');
            abort_unless(count($guest['occupants']) === count($this->cart($row)['rooms']) - 1, 422, 'Provide the lead guest for every additional room.');
            DB::table('website_multi_room_checkouts')->where('id', $id)->update([
                'status' => 'pending', 'guest_fingerprint' => $fingerprint,
                'guest_payload' => Crypt::encryptString(json_encode($guest, JSON_THROW_ON_ERROR)), 'updated_at' => now(),
            ]);
            return [...$this->present($this->row($hotel, $id)), 'idempotentReplay' => false];
        }, 3);
    }

    /**
     * Internal-only future adapter entry. Validated guest and cart are retained
     * on the real inventory hold. No HTTP controller invokes this method.
     */
    public function preparePrepaid(Hotel $hotel, array $input, array $guest, string $secret): array
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$secret),422,'Invalid checkout key.');
        $input=validator($input,[
            'checkIn'=>['required','date_format:Y-m-d'],'checkOut'=>['required','date_format:Y-m-d','after:checkIn'],
            'rooms'=>['required','array','list','min:2','max:4'],'rooms.*'=>['required','array:roomTypeId,adults,children'],
            'rooms.*.roomTypeId'=>['required','integer','min:1'],'rooms.*.adults'=>['required','integer','min:1','max:65535'],
            'rooms.*.children'=>['required','integer','min:0','max:65535'],
        ])->validate();
        $guest=validator($guest,[
            'firstName'=>['required','string','max:120','regex:/\S/u'],'lastName'=>['required','string','max:120','regex:/\S/u'],
            'email'=>['required','email','max:255'],'phone'=>['required','string','max:40','regex:/\S/u'],
            'occupants'=>['required','array','list','min:1','max:3'],'occupants.*'=>['required','array:firstName,lastName'],
            'occupants.*.firstName'=>['required','string','max:120','regex:/\S/u'],'occupants.*.lastName'=>['required','string','max:120','regex:/\S/u'],
        ])->validate();
        abort_unless(count($guest['occupants'])===count($input['rooms'])-1,422,'Provide a lead guest for each room.');
        $input['rooms']=array_map(fn($r)=>['roomTypeId'=>(string)$r['roomTypeId'],'adults'=>(int)$r['adults'],'children'=>(int)$r['children']],$input['rooms']);
        return DB::transaction(function () use ($hotel,$input,$guest,$secret): array {
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            $this->gate($hotel,true);
            $secretHash=hash('sha256',$secret);
            $fingerprint=hash_hmac('sha256',json_encode($this->canonical([$input,$guest]),JSON_THROW_ON_ERROR),(string)config('app.key'));
            $previous=DB::table('website_multi_room_checkouts')->where('hotel_id',$hotel->id)->where('secret_hash',$secretHash)->first();
            if ($previous!==null) {
                abort_unless($previous->payment_choice==='online' && hash_equals($previous->guest_fingerprint??'',$fingerprint),409,'Checkout key reused.');
                return [...$this->present($previous),'idempotentReplay'=>true,'paymentReference'=>'PMS-MULTI-LIVE-'.$previous->id];
            }
            $cart=$this->calculate($hotel,$input,true);
            try {\App\Services\Finance\MultiRoomGatewayAccountingPlan::build(array_column($cart['rooms'],'quote'),0);}
            catch (\InvalidArgumentException $e) {abort(422,$e->getMessage());}
            $single=DB::table('online_booking_holds')->where('hotel_id',$hotel->id)->where('status','held')->where('expires_at','>',now())->count();
            abort_if($single+self::activeRooms((int)$hotel->id)+count($cart['rooms'])>10,429,'Too many active online rooms.');
            $id=(string)Str::uuid();
            DB::table('website_multi_room_checkouts')->insert([
                'id'=>$id,'hotel_id'=>$hotel->id,'check_in'=>$cart['checkIn'],'check_out'=>$cart['checkOut'],
                'status'=>'pending','payment_choice'=>'online','expires_at'=>now()->addMinutes($this->policies->current($hotel)['paymentHoldMinutes']),
                'secret_hash'=>$secretHash,'quote_hash'=>hash('sha256',$id.'|'.$fingerprint),
                'quote_snapshot'=>json_encode($cart,JSON_THROW_ON_ERROR),'guest_fingerprint'=>$fingerprint,
                'guest_payload'=>Crypt::encryptString(json_encode($guest,JSON_THROW_ON_ERROR)),'created_at'=>now(),'updated_at'=>now(),
            ]);
            foreach ($cart['rooms'] as $index=>$line) DB::table('website_multi_room_lines')->insert([
                'checkout_id'=>$id,'room_type_id'=>$line['quote']['roomTypeId'],'position'=>$index+1,
            ]);
            return [...$this->present($this->row($hotel,$id,null,true)),'idempotentReplay'=>false,'paymentReference'=>'PMS-MULTI-LIVE-'.$id];
        },3);
    }

    public function decide(Hotel $hotel, int $actor, string $id, bool $confirm, bool $prepaid = false): array
    {
        return DB::transaction(function () use ($hotel, $actor, $id, $confirm,$prepaid): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $row = $this->row($hotel, $id,null,$prepaid);
            if ($row->status === ($confirm ? 'confirmed' : 'rejected')) return $this->present($row);
            abort_unless($this->status($row) === 'pending', 409, 'Checkout no longer pending.');
            $cart = $this->cart($row);
            $this->lockTypes($hotel, $this->input($cart)['rooms']);
            if (!$confirm) {
                DB::table('website_multi_room_checkouts')->where('id', $id)->update([
                    'status' => 'rejected', 'resolved_by' => $actor, 'guest_payload' => null, 'updated_at' => now(),
                ]);
                return $this->present($this->row($hotel, $id,null,$prepaid));
            }
            $this->gate($hotel,$prepaid);
            $receipt=$prepaid?app(\App\Services\Finance\MultiRoomLiveReceiptService::class)->lockForConversion($hotel,$row,$cart):null;
            // Release this cart's inventory inside the same transaction. Other
            // holds stay consuming; any failure restores the entire cart.
            DB::table('website_multi_room_checkouts')->where('id', $id)->update(['status' => 'converting']);
            $this->assertCurrent($hotel, $cart,$prepaid);
            $guest = json_decode(Crypt::decryptString($row->guest_payload), true, 512, JSON_THROW_ON_ERROR);
            $name = mb_substr(trim($guest['firstName'].' '.$guest['lastName']), 0, 120);
            $groupId = DB::table('group_reservations')->insertGetId([
                'hotel_id' => $hotel->id, 'reference' => 'GRP-'.Str::upper(Str::random(14)),
                'name' => mb_substr('Website - '.$name, 0, 120), 'contact_name' => $name,
                'idempotency_key' => 'website-multi-'.$id, 'payload_sha256' => $row->guest_fingerprint,
                'created_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $memberIds=[];
            foreach ($cart['rooms'] as $index => $line) {
                $person = $index === 0 ? $guest : $guest['occupants'][$index - 1];
                $guestId = $hotel->guests()->create([
                    'first_name' => $person['firstName'], 'last_name' => $person['lastName'],
                    ...($index === 0 ? ['email' => $guest['email'], 'phone' => $guest['phone']] : []),
                ])->id;
                $booking = $this->bookings->createFromWebsite($hotel, $actor, [
                    'idempotencyKey' => 'webmulti-'.$id.'-'.($index + 1), 'guestId' => $guestId,
                    'roomTypeId' => $line['quote']['roomTypeId'], 'checkIn' => $cart['checkIn'], 'checkOut' => $cart['checkOut'],
                    'ratePlanId' => $line['ratePlanId'], 'dynamicQuoteToken' => $line['dynamicQuoteToken'],
                    'taxReviewToken' => $line['taxReviewToken'], 'paymentPlan' => ['advanceMinor' => $prepaid?$line['quote']['advanceMinor']:0,
                        'advanceTiming' => $prepaid&&$line['quote']['advanceMinor']>0?'after_booking':'check_in', 'securityMinor' => $line['quote']['securityDepositMinor']],
                ]);
                $memberIds[]=(int)$booking['id'];
                DB::table('group_reservation_members')->insert(['hotel_id' => $hotel->id, 'group_reservation_id' => $groupId,
                    'reservation_record_id' => $booking['id'], 'position' => $index + 1, 'created_at' => now(), 'updated_at' => now()]);
            }
            if ($prepaid) app(\App\Services\Finance\MultiRoomLiveReceiptService::class)->postForGroup($hotel,$row,$cart,$receipt,$groupId,$memberIds,$actor);
            abort_unless($row->expires_at > now()->toDateTimeString(), 409, 'Checkout expired during confirmation.');
            DB::table('website_multi_room_checkouts')->where('id', $id)->update([
                'status' => 'confirmed', 'group_reservation_id' => $groupId, 'resolved_by' => $actor,
                'guest_payload' => null, 'updated_at' => now(),
            ]);
            return $this->present($this->row($hotel, $id,null,$prepaid));
        }, 3);
    }

    public function list(Hotel $hotel): array
    {
        return DB::table('website_multi_room_checkouts')->where('hotel_id', $hotel->id)->where('payment_choice','hotel')
            ->orderByRaw("CASE WHEN status = 'pending' AND expires_at > ? THEN 0 ELSE 1 END", [now()])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()->map(function ($row) {
                $result = $this->present($row);
                $guest = $result['status'] === 'pending' && $row->guest_payload !== null
                    ? json_decode(Crypt::decryptString($row->guest_payload), true, 512, JSON_THROW_ON_ERROR) : null;
                return [...$result, 'guest' => $guest, 'groupId' => $row->group_reservation_id === null ? null : (string) $row->group_reservation_id];
            })->all();
    }

    public function expire(): int
    {
        return DB::table('website_multi_room_checkouts')->whereIn('status', ['held','pending'])->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'guest_payload' => null, 'updated_at' => now()]);
    }
}
