<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HardeningContractTest extends TestCase
{
    use DatabaseTransactions;

    public function test_ping_returns_plain_pong(): void
    {
        $this->get('/api/ping')
            ->assertOk()
            ->assertSeeText('pong');
    }

    public function test_health_returns_200_when_database_is_up_and_503_when_database_fails(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('database', 'connected');

        DB::shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andThrow(new \RuntimeException('Connection refused'));

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('database', 'error');
    }

    public function test_unknown_api_endpoint_returns_spanish_404_json(): void
    {
        $this->getJson('/api/ruta-inexistente-xyz')
            ->assertStatus(404)
            ->assertJsonPath('message', 'Recurso o endpoint no encontrado.');
    }

    public function test_cors_allows_explicit_origin_with_credentials_and_rejects_evil_origin(): void
    {
        $evilPreflight = $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/auth/login');

        $evilHeader = $evilPreflight->headers->get('Access-Control-Allow-Origin');
        $this->assertNotSame('*', $evilHeader);
        $this->assertNotSame('https://evil.example', $evilHeader);

        $validPreflight = $this->withHeaders([
            'Origin' => 'https://www.sysengacademy.site',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/auth/login');

        $validPreflight->assertHeader('Access-Control-Allow-Origin', 'https://www.sysengacademy.site');
        $validPreflight->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    public function test_codelab_stream_requires_authentication_and_streams_sse_when_authenticated(): void
    {
        $this->getJson('/api/codelab/stream')->assertUnauthorized();

        $user = User::factory()->create(['role' => 'student']);
        Sanctum::actingAs($user);

        $response = $this->get('/api/codelab/stream');
        $response->assertOk();
        $this->assertStringContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));
    }
}
