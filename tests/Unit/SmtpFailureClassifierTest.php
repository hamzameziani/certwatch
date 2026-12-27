<?php

namespace Tests\Unit;

use App\Services\Alerts\SmtpFailureClassifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;

class SmtpFailureClassifierTest extends TestCase
{
    public function test_connection_failure_is_definitely_pre_send(): void
    {
        $classifier = new SmtpFailureClassifier;

        $this->assertTrue($classifier->isDefinitelyPreSend(
            new TransportException('Connection could not be established with host "127.0.0.1:1025": stream_socket_client(): Unable to connect'),
        ));
    }

    public function test_wrapped_connection_failure_is_definitely_pre_send(): void
    {
        $classifier = new SmtpFailureClassifier;
        $inner = new TransportException('Connection could not be established with host "smtp.example.test": Connection refused');
        $outer = new \RuntimeException('Mail send failed', 0, $inner);

        $this->assertTrue($classifier->isDefinitelyPreSend($outer));
    }

    public function test_ambiguous_smtp_failure_after_handoff_is_not_pre_send(): void
    {
        $classifier = new SmtpFailureClassifier;

        $this->assertFalse($classifier->isDefinitelyPreSend(
            new TransportException('Expected response code "250" but got code "451", with message "451 Temporary failure".'),
        ));
    }

    public function test_generic_exception_is_not_pre_send(): void
    {
        $classifier = new SmtpFailureClassifier;

        $this->assertFalse($classifier->isDefinitelyPreSend(new \RuntimeException('Connection could not be established')));
    }
}
