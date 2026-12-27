<?php

namespace App\Services\Alerts;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Distinguishes SMTP failures that demonstrably happened before any message
 * handoff (safe to retry) from ambiguous failures (record as unknown).
 */
class SmtpFailureClassifier
{
    public function isDefinitelyPreSend(Throwable $e): bool
    {
        $current = $e;
        $depth = 0;

        while ($current !== null && $depth < 10) {
            if ($current instanceof TransportExceptionInterface) {
                $message = strtolower($current->getMessage());

                // Symfony Mailer throws this exact message when the socket/greeting fails,
                // i.e. before EHLO/AUTH/MAIL FROM/DATA and before any message content is sent.
                if (str_starts_with($message, 'connection could not be established')) {
                    return true;
                }
            }

            $current = $current->getPrevious();
            $depth++;
        }

        return false;
    }
}
