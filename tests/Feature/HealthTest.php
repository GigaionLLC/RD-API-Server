<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * GET /healthz — the readiness probe the monitoring rules watch.
 *
 * Two things matter and they pull in opposite directions: a monitor has to be able to call it
 * without credentials, and whoever can call it must learn nothing about the deployment. So the
 * tests pin the status codes, the absence of detail in the body, and — because the failure
 * path is the one that writes to the log — that the driver's message never reaches the log
 * (a PDO exception message carries the DSN, and a DSN carries the password).
 */
class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reports_ok_when_the_database_answers(): void
    {
        $res = $this->get('/healthz');

        $res->assertOk()->assertExactJson(['status' => 'ok']);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
    }

    public function test_it_reports_a_failed_database_as_service_unavailable(): void
    {
        DB::shouldReceive('connection')->once()->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] refused'));

        $this->get('/healthz')
            ->assertStatus(503)
            ->assertExactJson(['status' => 'error', 'component' => 'database']);
    }

    public function test_the_failure_path_logs_the_exception_class_and_nothing_else(): void
    {
        Log::spy();
        DB::shouldReceive('connection')->once()->andThrow(
            new RuntimeException('mysql://rustdesk:hunter2@db:3306/rustdesk_api'),
        );

        $this->get('/healthz')->assertStatus(503);

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context = []): bool => ! str_contains($message.json_encode($context), 'hunter2'),
        );
    }

    public function test_it_is_reachable_without_a_token(): void
    {
        // A probe cannot hold a bearer token; that is the whole reason /metrics and /healthz
        // are separate endpoints.
        $this->get('/healthz')->assertOk();
        $this->get('/healthz')->assertHeader('Content-Type', 'application/json');
    }
}
