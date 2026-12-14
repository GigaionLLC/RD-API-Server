<?php

namespace Tests\Feature;

use App\Logging\RedactSecrets;
use App\Logging\RedactSecretsProcessor;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Tests\TestCase;

/**
 * Credential redaction in the log pipeline.
 *
 * A log outlives the session that wrote it: it is pasted into an issue, shipped to a SIEM and read
 * by whoever has shell access. The processor runs on every channel, so these tests check the rules
 * *and* that the rules are actually installed — a perfect redactor nobody calls protects nothing.
 */
class LogRedactionTest extends TestCase
{
    private function redactor(): RedactSecrets
    {
        return new RedactSecrets;
    }

    public function test_authorization_and_cookie_headers_are_replaced(): void
    {
        $out = $this->redactor()->redact(
            "Authorization: Bearer abcdefghijklmnop\nCookie: session=deadbeef; other=1\nX-Api-Key: k-123456",
        );

        $this->assertStringNotContainsString('abcdefghijklmnop', $out);
        $this->assertStringNotContainsString('deadbeef', $out);
        $this->assertStringNotContainsString('k-123456', $out);
        $this->assertStringContainsString('Authorization: <redacted>', $out);
        $this->assertStringContainsString('Cookie: <redacted>', $out);
    }

    public function test_bearer_tokens_are_redacted_even_without_a_header_name(): void
    {
        $out = $this->redactor()->redact('call failed: Authorization header was Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig');

        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $out);
        $this->assertStringContainsString('Bearer <redacted>', $out);
    }

    public function test_named_credentials_are_redacted_in_every_shape(): void
    {
        foreach ([
            'password=hunter2',
            'password: hunter2',
            '"password":"hunter2"',
            'client_secret=abc123',
            'access_token=xyz789',
            'refresh-token=xyz789',
            'remember_token=abcdef',
        ] as $line) {
            $out = $this->redactor()->redact('login '.$line.' done');

            $this->assertStringContainsString('<redacted>', $out, $line.' was not redacted');
            $this->assertStringNotContainsString('hunter2', $out);
            $this->assertStringNotContainsString('abc123', $out);
            $this->assertStringNotContainsString('xyz789', $out);
            $this->assertStringNotContainsString('abcdef', $out);
        }
    }

    public function test_query_string_secrets_are_redacted_but_the_rest_of_the_url_survives(): void
    {
        $out = $this->redactor()->redact('GET /api/heartbeat?id=123456789&token=topsecret&ua=linux failed');

        $this->assertStringNotContainsString('topsecret', $out);
        $this->assertStringContainsString('/api/heartbeat', $out);
        $this->assertStringContainsString('id=123456789', $out);
        $this->assertStringContainsString('ua=linux', $out);
        $this->assertStringContainsString('token=<redacted>', $out);
    }

    public function test_the_rendezvous_key_in_a_query_string_is_redacted(): void
    {
        $out = $this->redactor()->redact('GET /api/sysinfo?id=1&key=AAAABBBBCCCCDDDDEEEEFFFF');

        $this->assertStringNotContainsString('AAAABBBBCCCCDDDDEEEEFFFF', $out);
        $this->assertStringContainsString('key=<redacted>', $out);
    }

    public function test_ordinary_log_text_is_left_alone(): void
    {
        $line = 'Device 123456789 connected from 192.0.2.10 in 42 ms; tokenizer ready; keyboard=us';

        $this->assertSame($line, $this->redactor()->redact($line));
    }

    public function test_redaction_is_idempotent(): void
    {
        $once = $this->redactor()->redact('password=hunter2 Authorization: Bearer abcdefgh');
        $twice = $this->redactor()->redact($once);

        $this->assertSame($once, $twice);
    }

    public function test_the_processor_cleans_the_message_the_context_and_the_exception(): void
    {
        $handler = new TestHandler;
        $monolog = new Monolog('testing', [$handler]);
        $monolog->pushProcessor(new RedactSecretsProcessor($this->redactor()));

        $monolog->error('request failed with token=supersecret', [
            'url' => 'https://console.example.com/api/login?password=letmein',
            'exception' => new \RuntimeException('Unable to fetch https://id.example.com/x?access_token=leaked-token'),
            'device' => '123456789',
        ]);

        $record = $handler->getRecords()[0];

        $this->assertStringNotContainsString('supersecret', $record->message);
        $this->assertStringNotContainsString('letmein', $record->context['url']);
        $this->assertStringContainsString('console.example.com', $record->context['url']);
        $this->assertStringNotContainsString('leaked-token', (string) $record->context['exception']);
        $this->assertStringContainsString('RuntimeException', (string) $record->context['exception']);
        $this->assertSame('123456789', $record->context['device']);
    }

    public function test_every_channel_gets_the_processor(): void
    {
        $processors = Log::driver()->getLogger()->getProcessors();

        $this->assertTrue(
            collect($processors)->contains(fn ($processor): bool => $processor instanceof RedactSecretsProcessor),
            'The default log channel is writing records without credential redaction.',
        );
    }

    public function test_a_secret_written_to_the_log_file_never_reaches_the_file(): void
    {
        $path = storage_path('logs/laravel.log');
        $marker = 'redaction-'.bin2hex(random_bytes(4));

        Log::info($marker.' Authorization: Bearer ehb0aXNlY3JldA password=correct-horse token=abcd1234');

        $contents = File::exists($path) ? (string) File::get($path) : '';

        $this->assertStringContainsString($marker, $contents, 'The log line was not written at all.');

        $line = '';
        foreach (explode("\n", $contents) as $candidate) {
            if (str_contains($candidate, $marker)) {
                $line = $candidate;
            }
        }

        $this->assertStringNotContainsString('ehb0aXNlY3JldA', $line);
        $this->assertStringNotContainsString('correct-horse', $line);
        $this->assertStringNotContainsString('abcd1234', $line);
        $this->assertStringContainsString('<redacted>', $line);
    }
}
