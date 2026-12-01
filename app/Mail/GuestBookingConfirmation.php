<?php
declare(strict_types=1);
namespace App\Mail;
use Illuminate\Mail\Mailable;

final class GuestBookingConfirmation extends Mailable {
    public function __construct(private array $confirmation){}
    public function build():self {
        // Keep user-controlled strings out of the subject and headers.
        $mail=$this->subject('Your hotel booking is confirmed')
            ->view('mail.guest-booking-confirmation',['c'=>$this->confirmation])
            ->text('mail.guest-booking-confirmation-text',['c'=>$this->confirmation]);
        $reply=$this->confirmation['contactEmail'];
        if(filter_var($reply,FILTER_VALIDATE_EMAIL)!==false)$mail->replyTo($reply);
        return $mail;
    }
}
