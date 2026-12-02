<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Domain\Reservations\GuestConfirmationEmailService;
use App\Models\Hotel;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
final class GuestConfirmationEmailController {
    public function index(Hotel $hotel,GuestConfirmationEmailService $s):JsonResponse {
        return response()->json(['data'=>$s->index($hotel)])->header('Cache-Control','private, no-store');
    }
    public function update(Request $request,Hotel $hotel,GuestConfirmationEmailService $s):JsonResponse {
        $d=$request->validate(['revision'=>['required','integer','min:0'],'confirmationEmailEnabled'=>['required','boolean'],
            'lifecycleEmailEnabled'=>['sometimes','boolean'],'arrivalInstructions'=>['nullable','string','max:1200']]);
        return response()->json(['data'=>$s->save($hotel,(int)$request->user()->id,$d)])->header('Cache-Control','private, no-store');
    }
}
