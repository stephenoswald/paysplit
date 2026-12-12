<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class HealthAndCorrelationTest extends TestCase
{
    public function test_liveness_endpoint_reports_only_application_status(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);
    }

    public function test_readiness_endpoint_checks_database_connectivity(): void
    {
        DB::shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andReturn([]);

        $this->getJson('/api/v1/ready')
            ->assertOk()
            ->assertExactJson([
                'status' => 'ready',
                'checks' => ['database' => 'ok'],
            ]);
    }

    public function test_readiness_endpoint_returns_generic_unavailable_response_when_database_fails(): void
    {
        DB::shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andThrow(new RuntimeException('private connection detail'));

        $this->getJson('/api/v1/ready')
            ->assertServiceUnavailable()
            ->assertExactJson([
                'status' => 'unavailable',
                'checks' => ['database' => 'unavailable'],
            ])
            ->assertDontSee('private connection detail');
    }

    public function test_valid_request_id_is_returned_in_response_header(): void
    {
        $this->withHeader('X-Request-ID', 'trace_123-abc')
            ->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-Request-ID', 'trace_123-abc');
    }

    public function test_invalid_request_id_is_replaced_with_generated_uuid(): void
    {
        $response = $this->withHeader('X-Request-ID', 'bad request id')
            ->getJson('/api/v1/health')
            ->assertOk();

        $requestId = $response->headers->get('X-Request-ID');

        $this->assertIsString($requestId);
        $this->assertNotSame('bad request id', $requestId);
        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
            $requestId,
        );
    }
}
