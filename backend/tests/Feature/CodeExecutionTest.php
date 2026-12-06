<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\CodeExecutionController;
use App\Models\User;
use App\Services\LanguageRegistry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CodeExecutionTest extends TestCase
{
    use DatabaseTransactions;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('code-exec:ip:127.0.0.1');

        config([
            'sandbox.provider' => 'piston',
            'sandbox.url' => 'https://emkc.org/api/v2/piston',
            'sandbox.max_test_cases' => 20,
            'sandbox.daily_quota' => 300,
            'sandbox.rate_limit_per_minute' => 20,
        ]);

        $this->student = User::factory()->create(['role' => 'student']);
        RateLimiter::clear('code-exec:user:' . $this->student->getKey());
    }

    public function test_unauthenticated_cannot_execute_code(): void
    {
        $this->postJson('/api/code/execute', [
            'language' => 'python',
            'code' => 'print("test")',
        ])->assertUnauthorized();
    }

    public function test_get_languages_only_exposes_confirmed_sandbox_runtimes_plus_pseint(): void
    {
        Http::fake([
            'https://emkc.org/api/v2/piston/runtimes' => Http::response([
                ['language' => 'php', 'version' => '8.2.3', 'aliases' => []],
                ['language' => 'python', 'version' => '3.10.0', 'aliases' => ['py']],
            ], 200),
        ]);

        $response = $this->getJson('/api/languages');

        $response->assertStatus(200)
            ->assertJsonStructure([
                '*' => ['id', 'label', 'mode', 'sample', 'engine'],
            ]);

        $ids = array_column($response->json(), 'id');
        $this->assertEquals(['pseint', 'php', 'python'], $ids);
        $this->assertNotContains('bash', $ids);
        $this->assertNotContains('rust', $ids);
    }

    public function test_get_languages_falls_back_to_local_only_when_sandbox_unconfigured(): void
    {
        config(['sandbox.url' => '']);

        $response = $this->getJson('/api/languages')->assertOk();
        $ids = array_column($response->json(), 'id');

        $this->assertSame(['pseint'], $ids);
    }

    public function test_execute_pseint_returns_local_engine_flag(): void
    {
        Sanctum::actingAs($this->student);

        $response = $this->postJson('/api/code/execute', [
            'language' => 'pseint',
            'code' => 'Algoritmo Test\n    Escribir "Hola"\nFinAlgoritmo',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('language', 'pseint')
            ->assertJsonPath('engine', 'local');
        $this->assertStringContainsString('navegador', (string) $response->json('message'));
    }

    public function test_execute_php_via_piston_sandbox_success(): void
    {
        Sanctum::actingAs($this->student);

        Http::fake([
            'https://emkc.org/api/v2/piston/runtimes' => Http::response([
                ['language' => 'php', 'version' => '8.2.3'],
            ], 200),
            'https://emkc.org/api/v2/piston/execute' => Http::response([
                'run' => [
                    'stdout' => "¡Hola, mundo!\n",
                    'stderr' => '',
                    'code' => 0,
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/code/execute', [
            'language' => 'php',
            'code' => '<?php echo "¡Hola, mundo!\n";',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('language', 'php')
            ->assertJsonPath('engine', 'piston')
            ->assertJsonPath('stdout', "¡Hola, mundo!\n")
            ->assertJsonPath('exit_code', 0)
            ->assertJsonPath('tests', []);
    }

    public function test_execute_returns_503_when_sandbox_is_unconfigured_and_never_runs_locally(): void
    {
        Sanctum::actingAs($this->student);
        config(['sandbox.url' => '']);

        $response = $this->postJson('/api/code/execute', [
            'language' => 'python',
            'code' => 'print(42)',
        ]);

        $response->assertStatus(503)
            ->assertJsonPath('error', 'sandbox_unconfigured');
    }

    public function test_execute_returns_503_when_sandbox_is_unreachable(): void
    {
        Sanctum::actingAs($this->student);

        Http::fake([
            'https://emkc.org/api/v2/piston/runtimes' => Http::response([], 503),
            'https://emkc.org/api/v2/piston/execute' => Http::response(['message' => 'error'], 503),
        ]);

        $this->postJson('/api/code/execute', [
            'language' => 'python',
            'code' => 'print(42)',
        ])->assertStatus(503)
            ->assertJsonPath('error', 'sandbox_unavailable');
    }

    public function test_execute_with_tests_evaluates_against_sandbox(): void
    {
        Sanctum::actingAs($this->student);

        Http::fake([
            'https://emkc.org/api/v2/piston/runtimes' => Http::response([
                ['language' => 'python', 'version' => '3.10.0'],
            ], 200),
            'https://emkc.org/api/v2/piston/execute' => Http::sequence()
                ->push(['run' => ['stdout' => "4\n", 'stderr' => '', 'code' => 0]], 200)
                ->push(['run' => ['stdout' => "4\n", 'stderr' => '', 'code' => 0]], 200)
                ->push(['run' => ['stdout' => "9\n", 'stderr' => '', 'code' => 0]], 200),
        ]);

        $response = $this->postJson('/api/code/execute', [
            'language' => 'python',
            'code' => 'a = int(input()); print(a * a)',
            'tests' => [
                ['input' => '2', 'expected' => '4'],
                ['input' => '3', 'expected' => '9'],
            ],
        ]);

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertCount(2, $data['tests']);
        $this->assertTrue($data['tests'][0]['passed']);
        $this->assertTrue($data['tests'][1]['passed']);
    }

    public function test_execute_propagates_compile_and_runtime_errors_from_sandbox(): void
    {
        Sanctum::actingAs($this->student);

        Http::fake([
            'https://emkc.org/api/v2/piston/runtimes' => Http::response([
                ['language' => 'cpp', 'version' => '10.2.0'],
            ], 200),
            'https://emkc.org/api/v2/piston/execute' => Http::response([
                'compile' => [
                    'stdout' => '',
                    'stderr' => "main.cpp:2:5: error: expected ';'",
                    'code' => 1,
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/code/execute', [
            'language' => 'cpp',
            'code' => 'int main() { return 0 }',
        ])->assertOk();

        $this->assertSame(1, $response->json('exit_code'));
        $this->assertStringContainsString("expected ';'", (string) $response->json('stderr'));
    }

    public function test_execute_rejects_bash_and_unknown_languages(): void
    {
        Sanctum::actingAs($this->student);

        $this->postJson('/api/code/execute', [
            'language' => 'bash',
            'code' => 'cat /etc/passwd',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['language']);

        $this->postJson('/api/code/execute', [
            'language' => 'invalid_lang',
            'code' => 'print("test")',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['language']);
    }

    public function test_execute_enforces_maximum_test_cases_limit(): void
    {
        Sanctum::actingAs($this->student);

        $tests = array_fill(0, 21, ['input' => '1', 'expected' => '1']);

        $this->postJson('/api/code/execute', [
            'language' => 'python',
            'code' => 'print(input())',
            'tests' => $tests,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['tests']);
    }

    public function test_execute_enforces_user_daily_quota_and_rate_limit(): void
    {
        Sanctum::actingAs($this->student);

        config(['sandbox.daily_quota' => 2]);

        Http::fake([
            'https://emkc.org/api/v2/piston/runtimes' => Http::response([
                ['language' => 'python', 'version' => '3.10.0'],
            ], 200),
            'https://emkc.org/api/v2/piston/execute' => Http::response([
                'run' => ['stdout' => "ok\n", 'stderr' => '', 'code' => 0],
            ], 200),
        ]);

        $this->postJson('/api/code/execute', ['language' => 'python', 'code' => 'print(1)'])->assertOk();
        $this->postJson('/api/code/execute', ['language' => 'python', 'code' => 'print(2)'])->assertOk();
        $this->postJson('/api/code/execute', ['language' => 'python', 'code' => 'print(3)'])
            ->assertStatus(429)
            ->assertJsonPath('error', 'daily_quota_exceeded');
    }

    public function test_matches_output_intelligence_rules(): void
    {
        $this->assertTrue(CodeExecutionController::matchesOutput("Hola Mundo\n", 'Hola Mundo'));
        $this->assertTrue(CodeExecutionController::matchesOutput('hola mundo', 'HOLA MUNDO'));
        $this->assertTrue(CodeExecutionController::matchesOutput("Ingrese nombre:\nHola Ana", 'Hola Ana'));
        $this->assertTrue(CodeExecutionController::matchesOutput('Resultado: 42', '42'));
        $this->assertTrue(CodeExecutionController::matchesOutput('121.000', '121'));
        $this->assertTrue(CodeExecutionController::matchesOutput('0', '0.0'));
        $this->assertTrue(CodeExecutionController::matchesOutput('5 10 15', "5\n10\n15"));
        $this->assertFalse(CodeExecutionController::matchesOutput('5 10 16', "5\n10\n15"));
    }

    public function test_language_registry_excludes_bash_and_validates_entries(): void
    {
        $languages = LanguageRegistry::all();
        $this->assertCount(12, $languages);
        $this->assertNull(LanguageRegistry::get('bash'));
        $this->assertTrue(LanguageRegistry::isLocal('pseint'));
        $this->assertTrue(LanguageRegistry::isPiston('python'));
    }
}
