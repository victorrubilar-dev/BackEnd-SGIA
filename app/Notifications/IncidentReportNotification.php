<?php

namespace App\Notifications;

use App\Models\IncidentReport;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso de informe de novedades: nuevo informe (pañol, administración y dirección)
 * o cambio de estado (quien lo reportó).
 */
class IncidentReportNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public IncidentReport $report, public string $message) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['broadcast', 'mail', ExpoPushChannel::class];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject("Informe de novedades {$this->report->code}")->line($this->message);
    }

    /**
     * Push a la app móvil: al docente, el cambio de estado de su informe; a dirección, el informe nuevo.
     *
     * @return array{title: string, body: string, data: array<string, mixed>}
     */
    public function toExpo(object $notifiable): array
    {
        $own = $notifiable->getKey() === $this->report->reported_by;

        return [
            'title' => $own ? "Informe {$this->report->code}" : 'Nuevo informe de novedades',
            'body' => $this->message,
            'data' => ['type' => 'incident_report', 'incident_report_id' => $this->report->id, 'status' => $this->report->status],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'incident_report_id' => $this->report->id,
            'code' => $this->report->code,
            'status' => $this->report->status,
            'message' => $this->message,
        ];
    }
}
