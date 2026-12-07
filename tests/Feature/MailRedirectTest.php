<?php

namespace Tests\Feature;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** `mail.demo` (MAIL_TO_ADDRESS, MAIL_TO_ALLOW): en la demostración el correo va a casillas propias. */
class MailRedirectTest extends TestCase
{
    /** @return array{to: list<string>, cc: list<string>} */
    private function send(string $to, ?string $cc = null): array
    {
        Mail::purge('array');
        Mail::mailer('array')->raw('Reporte', function (Message $m) use ($to, $cc) {
            $m->to($to)->subject('SGIA');
            if ($cc) {
                $m->cc($cc);
            }
        });
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $emails = fn (array $list) => array_map(fn ($a) => $a->getAddress(), $list);

        return ['to' => $emails($sent->getTo()), 'cc' => $emails($sent->getCc())];
    }

    private function demo(?string $to, array $allow = []): void
    {
        config(['mail.demo' => ['to' => $to, 'allow' => $allow]]);
    }

    public function test_without_demo_inbox_mail_goes_to_its_recipients(): void
    {
        $this->demo(null);

        $this->assertSame(['to' => ['director@sgia.cl'], 'cc' => ['panol@sgia.cl']], $this->send('director@sgia.cl', 'panol@sgia.cl'));
    }

    public function test_recipients_not_allowed_go_only_to_the_demo_inbox(): void
    {
        $this->demo('demo@ejemplo.cl');

        $this->assertSame(['to' => ['demo@ejemplo.cl'], 'cc' => []], $this->send('director@sgia.cl', 'panol@sgia.cl'));
    }

    public function test_allowed_recipient_receives_it_directly(): void
    {
        $this->demo('demo@ejemplo.cl', ['proveedor@ejemplo.cl']);

        $this->assertSame(['to' => ['Proveedor@Ejemplo.cl'], 'cc' => []], $this->send('Proveedor@Ejemplo.cl'));
    }

    public function test_mixed_recipients_keep_the_allowed_and_add_the_demo_inbox(): void
    {
        $this->demo('demo@ejemplo.cl', ['proveedor@ejemplo.cl']);

        $this->assertSame(['to' => ['proveedor@ejemplo.cl', 'demo@ejemplo.cl'], 'cc' => []], $this->send('proveedor@ejemplo.cl', 'director@sgia.cl'));
    }
}
