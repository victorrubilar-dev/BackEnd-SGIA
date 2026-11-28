<?php

namespace App\Notifications;

use App\Models\Loan;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** Aviso al pañol cuando un docente envía una solicitud de préstamo (REQ-10, HU-30). */
class NewLoanRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Loan $loan) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['broadcast', 'mail', ExpoPushChannel::class];
    }

    private function message(): string
    {
        $date = Carbon::parse($this->loan->loan_date)->format('d-m-Y');

        return "{$this->loan->borrower_name} pidió material para {$this->loan->subject} el {$date}.";
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject("Nueva solicitud de préstamo {$this->loan->code}")->line($this->message());
    }

    /** @return array{title: string, body: string, data: array<string, mixed>} */
    public function toExpo(object $notifiable): array
    {
        return ['title' => 'Nueva solicitud de préstamo', 'body' => $this->message(), 'data' => ['type' => 'loan_request', 'loan_id' => $this->loan->id]];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['loan_id' => $this->loan->id, 'code' => $this->loan->code, 'message' => $this->message()];
    }
}
