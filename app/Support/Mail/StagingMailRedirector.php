<?php

namespace App\Support\Mail;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;

class StagingMailRedirector
{
    public function handle(MessageSending $event): ?bool
    {
        $enabled = (bool) config('mail.redirect.enabled', false);
        $required = (bool) config('mail.redirect.required', false);

        if (! $enabled) {
            if ($required) {
                $this->audit('MAIL_REDIRECT_BLOCKED', [], 'La redirección obligatoria está deshabilitada.');

                return false;
            }

            return null;
        }

        $redirectTo = trim((string) config('mail.redirect.to'));

        if (! filter_var($redirectTo, FILTER_VALIDATE_EMAIL)) {
            $this->audit('MAIL_REDIRECT_BLOCKED', [], 'La casilla de pruebas no es válida.');

            return false;
        }

        $message = $event->message;
        $originalRecipients = collect([
            ...$message->getTo(),
            ...$message->getCc(),
            ...$message->getBcc(),
        ])->map(fn (Address $address): string => strtolower($address->getAddress()))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($originalRecipients === []) {
            $this->audit('MAIL_REDIRECT_BLOCKED', [], 'El correo no contiene destinatarios originales.');

            return false;
        }

        $message->getHeaders()->addTextHeader('X-KP-Original-To', implode(', ', $originalRecipients));
        $message->to(new Address($redirectTo));
        $message->cc();
        $message->bcc();

        $this->audit('MAIL_REDIRECTED_TO_TEST_INBOX', [
            'original_recipients' => $originalRecipients,
            'redirected_to' => strtolower($redirectTo),
            'subject' => $message->getSubject(),
        ]);

        return null;
    }

    private function audit(string $event, array $context, ?string $reason = null): void
    {
        if ($reason !== null) {
            $context['reason'] = $reason;
        }

        Log::channel((string) config('mail.redirect.audit_channel', 'mail_audit'))
            ->info($event, $context);
    }
}
