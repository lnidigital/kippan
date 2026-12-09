<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunHttpTransport;
use Tests\TestCase;

class MailgunMailerTest extends TestCase
{
    public function test_the_mailgun_mailer_sends_through_the_https_api(): void
    {
        config(['services.mailgun' => ['domain' => 'mg.example.com', 'secret' => 'key-test', 'endpoint' => 'api.eu.mailgun.net', 'scheme' => 'https']]);

        $transport = Mail::mailer('mailgun')->getSymfonyTransport();

        $this->assertInstanceOf(MailgunHttpTransport::class, $transport);
        $this->assertSame('mailgun+https://api.eu.mailgun.net?domain=mg.example.com', (string) $transport);
    }
}
