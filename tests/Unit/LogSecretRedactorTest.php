<?php

namespace Tests\Unit;

use App\Support\LogSecretRedactor;
use PHPUnit\Framework\TestCase;

/**
 * Credential masking for the console log viewer.
 *
 * The counterpart matters as much as the masking: this runs on an operator's own screen, where
 * "which device, which port, which route" is the answer they came for. A redactor that blanks
 * everything is as useless as one that blanks nothing, so both directions are pinned here.
 */
class LogSecretRedactorTest extends TestCase
{
    public function test_it_masks_credentials_by_the_name_they_are_given(): void
    {
        $redactor = new LogSecretRedactor;

        foreach ([
            'login failed for password=hunter2',
            '"api_key": "sk-live-abc123"',
            'DB_PASSWORD=sup3rsecret in config',
            'access_token:abc123def456',
            'secret=federation-secret',
            'client_secret=shhh',
        ] as $line) {
            $out = $redactor->redact($line);

            $this->assertStringNotContainsString('hunter2', $out);
            $this->assertStringNotContainsString('sk-live-abc123', $out);
            $this->assertStringNotContainsString('sup3rsecret', $out);
            $this->assertStringNotContainsString('abc123def456', $out);
            $this->assertStringNotContainsString('federation-secret', $out);
            $this->assertStringNotContainsString('shhh', $out);
            $this->assertStringContainsString(LogSecretRedactor::MASK, $out, $line);
        }
    }

    public function test_it_masks_whole_headers(): void
    {
        $out = (new LogSecretRedactor)->redact(
            'request: Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.signature'
        );

        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $out);
        $this->assertStringContainsString('Authorization: <redacted>', $out);
    }

    public function test_it_masks_the_entire_query_string_of_a_url(): void
    {
        // A signed URL's signature covers every other parameter, so leaving the rest is leaking
        // the shape of the credential.
        $out = (new LogSecretRedactor)->redact('POST https://api.example.test/v1/hook?id=7&sign=deadbeef');

        $this->assertStringNotContainsString('deadbeef', $out);
        $this->assertStringNotContainsString('id=7', $out);
        $this->assertStringContainsString('https://api.example.test/v1/hook?<redacted>', $out);
    }

    public function test_it_masks_telegram_bot_tokens_in_the_path(): void
    {
        $out = (new LogSecretRedactor)->redact('GET https://api.telegram.org/bot123456789:AAHsecretTOKEN/sendMessage');

        $this->assertStringNotContainsString('AAHsecretTOKEN', $out);
        $this->assertStringContainsString('/bot<redacted>/sendMessage', $out);
    }

    public function test_it_masks_long_key_material_but_not_ids(): void
    {
        $redactor = new LogSecretRedactor;
        $key = base64_encode(str_repeat('k', 32));

        $out = $redactor->redact('rustdesk-key: '.$key.' peer 345890346');

        $this->assertStringNotContainsString($key, $out);
        // A nine-digit peer id is not a key, and the operator needs it.
        $this->assertStringContainsString('345890346', $out);
    }

    public function test_ordinary_log_content_is_left_alone(): void
    {
        // The line an operator opens the viewer for. Every one of these has been mangled by a
        // "redact anything that looks secret" rule at some point.
        $keep = [
            '[2026-08-17 02:00:00] production.INFO: GET https://example.test/admin/devices 200 41ms',
            'device 123456789 from 203.0.113.44 connected on port 21118',
            'my_token_count=3 and tokens_requested=12',
            'Session expired for user 42 (token not present)',
            'queue: processed 3 jobs in 812ms',
            'SELECT * FROM devices WHERE rustdesk_id = ?',
        ];

        foreach ($keep as $line) {
            $this->assertSame($line, (new LogSecretRedactor)->redact($line));
        }
    }
}
