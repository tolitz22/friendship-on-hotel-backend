<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Domain\Reservations\GuestCancellationService;
use App\Models\Hotel;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
final class GuestCancellationRequestController {
 public function index(Hotel $hotel,GuestCancellationService $s):JsonResponse{return response()->json(['data'=>$s->index($hotel)])->header('Cache-Control','private, no-store');}
 public function resolve(Request $request,Hotel $hotel,string $id,GuestCancellationService $s):JsonResponse{
  $d=$request->validate(['decision'=>['required','in:completed,declined'],'note'=>['required','string','min:10','max:500','regex:/\S/u']]);
  return response()->json(['data'=>$s->resolve($hotel,$id,(int)$request->user()->id,$d['decision'],$d['note'])])->header('Cache-Control','private, no-store');
 }
}
