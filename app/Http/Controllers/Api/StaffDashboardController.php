<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Middleware\EnsureHotelPermission;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StaffDashboardController
{
    public function __invoke(Request $request,Hotel $hotel): JsonResponse
    {
        $member=$request->user()->memberships()->where('hotel_id',$hotel->id)->where('is_active',true)->firstOrFail();
        $permissions=EnsureHotelPermission::effectiveForMembership($member);
        $may=fn(string $key):bool=>in_array($key,$permissions,true);
        $today=CarbonImmutable::today($hotel->timezone?:'Asia/Manila')->toDateString();
        $result=['hotelId'=>(string)$hotel->id,'date'=>$today,'currency'=>$hotel->currency?:'PHP','metrics'=>[]];
        $bookings=DB::table('reservation_records')->where('hotel_id',$hotel->id);
        if ($may('dashboard.occupancy')) {
            $rooms=DB::table('rooms')->where('hotel_id',$hotel->id)->count();
            $occupied=(clone $bookings)->where('lifecycle_state','checked_in')->whereNotNull('assigned_room_id')->distinct()->count('assigned_room_id');
            $result['metrics']['totalRooms']=$rooms;
            $result['metrics']['occupiedRooms']=$occupied;
        }
        if ($may('dashboard.arrivals')) $result['metrics']['arrivals']=(clone $bookings)->where('check_in',$today)->where('lifecycle_state','confirmed')->count();
        if ($may('dashboard.departures')) $result['metrics']['departures']=(clone $bookings)->where('check_out',$today)->where('lifecycle_state','checked_in')->count();
        if ($may('dashboard.alerts')) $result['metrics']['overdueDepartures']=(clone $bookings)->where('check_out','<',$today)->where('lifecycle_state','checked_in')->count();
        if ($may('dashboard.housekeeping')) {
            $tasks=DB::table('housekeeping_tasks')->where('hotel_id',$hotel->id);
            $result['metrics']['openCleaningTasks']=(clone $tasks)->whereIn('status',['todo','in_progress'])->count();
        }
        if ($may('dashboard.revenue')) {
            $input=Request::create('/','GET',['from'=>$today,'to'=>$today]);
            $report=app(OccupancyRatesReportController::class)($input,$hotel)->getData(true);
            $result['metrics']['roomChargesMinor']=$report['data']['nights'][0]['roomRevenueMinor']??null;
        }
        if ($may('dashboard.finance')) {
            $date=CarbonImmutable::parse($today)->subDay()->toDateString();
            $input=Request::create('/','GET',['date'=>$date]);
            $report=app(NightAuditFinancialReportController::class)($input,$hotel)->getData(true)['data'];
            $result['metrics']['accountingDate']=$date;
            $result['metrics']['recognizedRevenueMinor']=$report['kpis']['recognizedRoomRevenueMinor'];
            $result['metrics']['netExpenseMinor']=$report['expenses']['netExpenseMinor'];
        }
        return response()->json(['data'=>$result])->header('Cache-Control','private, no-store');
    }
}
