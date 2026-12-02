<?php
declare(strict_types=1);
namespace App\Mail;
use Illuminate\Mail\Mailable;
final class GuestBookingLookupCode extends Mailable {
 public function __construct(private string $code){}
 public function build():self {
  return $this->subject('Your booking verification code')->view('mail.guest-booking-lookup-code',['code'=>$this->code])
   ->text('mail.guest-booking-lookup-code-text',['code'=>$this->code]);
 }
}
