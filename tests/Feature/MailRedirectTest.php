<?php

namespace Tests\Feature;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** `mail.to` (MAIL_TO_ADDRESS): en la demostración todo correo de la app llega solo a una casilla propia. */
class MailRedirectTest extends TestCase
{
    private function sentTo(): array
    {
        Mail::purge('array');
        Mail::mailer('array')->raw('Reporte', fn (Message $m) => $m->to('director@sgia.cl')->cc('panol@sgia.cl')->subject('SGIA'));
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

        return array_map(fn ($a) => $a->getAddress(), [...$sent->getTo(), ...$sent->getCc()]);
    }

    public function test_without_redirect_mail_goes_to_its_recipients(): void
    {
        config(['mail.to' => ['address' => null, 'name' => null]]);

        $this->assertSame(['director@sgia.cl', 'panol@sgia.cl'], $this->sentTo());
    }

    public function test_redirect_sends_everything_only_to_the_demo_inbox(): void
    {
        config(['mail.to' => ['address' => 'demo@ejemplo.cl', 'name' => 'SGIA demostración']]);

        $this->assertSame(['demo@ejemplo.cl'], $this->sentTo());
    }
}
