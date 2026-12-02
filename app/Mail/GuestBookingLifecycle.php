<?php
declare(strict_types=1);
namespace App\Mail;
use Illuminate\Mail\Mailable;
final class GuestBookingLifecycle extends Mailable {
 public function __construct(private array $details){}
 public function build():self{
  $subject=match($this->details['kind']){'cancelled'=>'Your hotel booking has been cancelled','amended'=>'Your hotel booking dates have changed','rejected'=>'Your hotel booking request was not accepted','refund_verified'=>'Your hotel refund has been reviewed','cancel_requested'=>'Your cancellation request was received','cancel_declined'=>'Your cancellation request was not approved'};
  $mail=$this->subject($subject)->view('mail.guest-booking-lifecycle',['c'=>$this->details,'heading'=>$subject])->text('mail.guest-booking-lifecycle-text',['c'=>$this->details,'heading'=>$subject]);
  if(filter_var($this->details['contactEmail'],FILTER_VALIDATE_EMAIL)!==false)$mail->replyTo($this->details['contactEmail']);
  return $mail;
 }
}
