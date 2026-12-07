<?php

namespace App\Mail;

use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Correo del sitio de demostración (`mail.demo`): todo destinatario que no esté en `mail.demo.allow` se quita y el
 * correo va a `mail.demo.to`. Así los proveedores y cuentas sembrados (algunos con direcciones reales de empresas)
 * nunca reciben nada, y las casillas propias de la demo sí.
 */
class DemoMailRedirect
{
    public function handle(MessageSending $event): void
    {
        $inbox = config('mail.demo.to');
        if (! $inbox) {
            return;
        }

        $allow = config('mail.demo.allow', []);
        $message = $event->message;
        $redirected = false;

        foreach (['To', 'Cc', 'Bcc'] as $field) {
            $all = $message->{'get'.$field}();
            $kept = array_values(array_filter($all, fn (Address $a) => in_array(strtolower($a->getAddress()), $allow, true)));
            $redirected = $redirected || count($kept) < count($all);
            $message->getHeaders()->remove($field);
            if ($kept !== []) {
                $message->{'add'.$field}(...$kept);
            }
        }

        if ($redirected) {
            $message->addTo($inbox);
        }
    }
}
