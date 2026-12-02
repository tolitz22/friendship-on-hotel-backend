<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Domain\Reservations\GuestBookingLookupService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
final class GuestBookingLookupController {
 private function requireJsonBody(Request $r):void {
  abort_unless($r->isJson()&&$r->query->count()===0,400,'Submit a JSON body without query parameters.');
 }
 private function response(array $data,int $status=200):JsonResponse{return response()->json(['data'=>$data],$status)->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');}
 public function requestCode(Request $r,string $slug,GuestBookingLookupService $s):JsonResponse{
  $this->requireJsonBody($r);
  $d=$r->validate(['reference'=>['required','string','max:48','regex:/^[A-Za-z0-9_-]+$/D'],'email'=>['required','string','email:rfc','max:255']]);
  return $this->response($s->requestCode($slug,$d['reference'],$d['email']),202);
 }
 public function verify(Request $r,string $slug,GuestBookingLookupService $s):JsonResponse{
  $this->requireJsonBody($r);
  $d=$r->validate(['challengeId'=>['required','uuid'],'code'=>['required','string','regex:/^[0-9]{6}$/D']]);
  return $this->response($s->verify($slug,$d['challengeId'],$d['code']));
 }
 private function token(Request $r):string{$this->requireJsonBody($r);return $r->validate(['accessToken'=>['required','string','regex:/^[a-f0-9]{64}$/D']])['accessToken'];}
 public function details(Request $r,string $slug,GuestBookingLookupService $s):JsonResponse{return $this->response($s->details($slug,$this->token($r)));}
 public function cancellationPreview(Request $r,string $slug,GuestBookingLookupService $s):JsonResponse {
  return $this->response($s->withBooking($slug,$this->token($r),fn($hotel,$booking)=>app(\App\Domain\Reservations\GuestCancellationService::class)->preview($hotel,$booking)));
 }
 public function cancel(Request $r,string $slug,GuestBookingLookupService $s):JsonResponse {
  $token=$this->token($r);
  $d=$r->validate(['previewVersion'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'acceptCancellation'=>['required','accepted']]);
  return $this->response($s->withBooking($slug,$token,fn($hotel,$booking)=>app(\App\Domain\Reservations\GuestCancellationService::class)->submit($hotel,$booking,$d['previewVersion'])));
 }
 public function logout(Request $r,string $slug,GuestBookingLookupService $s):JsonResponse{$s->logout($slug,$this->token($r));return $this->response(['loggedOut'=>true]);}
}
