<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LanguageRegistry;
use App\Services\SandboxExecutorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CodeExecutionController extends Controller
{
    private const MAX_CODE_SIZE = 65536;

    private const MAX_STDIN_SIZE = 16384;

    private const RATE_LIMIT_DECAY = 60;

    public function __construct(
        private readonly SandboxExecutorService $sandbox
    ) {}

    public function languages(): JsonResponse
    {
        return response()->json($this->sandbox->availableLanguages());
    }

    public function execute(Request $request): JsonResponse
    {
        $key = $this->rateLimitKey($request);
        $maxPerMinute = max(1, (int) config('sandbox.rate_limit_per_minute', 20));

        $executed = RateLimiter::attempt(
            $key,
            $maxPerMinute,
            fn () => $this->executeCode($request),
            self::RATE_LIMIT_DECAY
        );

        if (! $executed) {
            return response()->json([
                'message' => 'Demasiadas solicitudes de ejecución. Intenta de nuevo en unos segundos.',
                'error' => 'rate_limited',
                'retry_after' => RateLimiter::availableIn($key),
            ], 429);
        }

        return $executed;
    }

    private function executeCode(Request $request): JsonResponse
    {
        $maxTests = max(1, (int) config('sandbox.max_test_cases', 20));

        $validator = Validator::make($request->all(), [
            'language' => ['required', 'string', 'in:' . implode(',', array_keys(LanguageRegistry::keyed()))],
            'code' => ['required', 'string', 'max:' . self::MAX_CODE_SIZE],
            'stdin' => ['nullable', 'string', 'max:' . self::MAX_STDIN_SIZE],
            'tests' => ['nullable', 'array', 'max:' . $maxTests],
            'tests.*.input' => ['nullable', 'string', 'max:' . self::MAX_STDIN_SIZE],
            'tests.*.expected' => ['required_with:tests.*.input', 'string', 'max:' . self::MAX_STDIN_SIZE],
        ], [
            'tests.max' => "No se pueden ejecutar más de {$maxTests} casos de prueba por solicitud.",
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $language = $request->string('language')->value();
        $code = $request->string('code')->value();
        $stdin = $request->string('stdin')->value();
        $tests = $request->input('tests', []);

        if (LanguageRegistry::isLocal($language)) {
            return response()->json([
                'stdout' => '',
                'stderr' => '',
                'exit_code' => 0,
                'tests' => [],
                'execution_time_ms' => 0,
                'language' => $language,
                'engine' => 'local',
                'message' => 'PSeInt se ejecuta localmente en el navegador.',
            ], 200);
        }

        if (! $this->consumeDailyQuota($request)) {
            return response()->json([
                'message' => 'Alcanzaste tu cuota diaria de ejecuciones en sandbox. Intenta mañana.',
                'error' => 'daily_quota_exceeded',
            ], 429);
        }

        if (! $this->sandbox->isConfigured()) {
            return response()->json([
                'message' => 'El servicio sandbox de ejecución de código no está disponible en este momento.',
                'error' => 'sandbox_unconfigured',
            ], 503);
        }

        $startTime = microtime(true);
        $budgetMs = max(3000, (int) config('sandbox.max_request_budget_ms', 25000));

        try {
            $result = $this->sandbox->execute($language, $code, $stdin);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'sandbox_unavailable',
                'execution_time_ms' => max(1, (int) round((microtime(true) - $startTime) * 1000)),
            ], 503);
        }

        $testResults = [];
        if (!empty($tests)) {
            foreach ($tests as $test) {
                $elapsedMs = (microtime(true) - $startTime) * 1000;
                if ($elapsedMs > $budgetMs) {
                    $testResults[] = [
                        'input' => $test['input'] ?? '',
                        'expected' => trim((string) ($test['expected'] ?? '')),
                        'actual' => '',
                        'passed' => false,
                        'stderr' => 'Presupuesto máximo de tiempo por solicitud excedido.',
                        'exit_code' => 124,
                    ];
                    continue;
                }

                $input = (string) ($test['input'] ?? '');
                $expected = trim((string) ($test['expected'] ?? ''));

                try {
                    $caseResult = $this->sandbox->execute($language, $code, $input);
                } catch (RuntimeException $e) {
                    $testResults[] = [
                        'input' => $input,
                        'expected' => $expected,
                        'actual' => '',
                        'passed' => false,
                        'stderr' => $e->getMessage(),
                        'exit_code' => 1,
                    ];
                    continue;
                }

                $actual = trim($caseResult['stdout']);
                $passed = self::matchesOutput($actual, $expected) && $caseResult['exit_code'] === 0;

                $testResults[] = [
                    'input' => $input,
                    'expected' => $expected,
                    'actual' => $actual,
                    'passed' => $passed,
                    'stderr' => !empty($caseResult['stderr']) ? trim($caseResult['stderr']) : null,
                    'exit_code' => $caseResult['exit_code'],
                ];
            }
        }

        $executionTimeMs = max(1, (int) round((microtime(true) - $startTime) * 1000));

        return response()->json([
            'stdout' => $result['stdout'],
            'stderr' => $result['stderr'],
            'exit_code' => $result['exit_code'],
            'tests' => $testResults,
            'execution_time_ms' => $executionTimeMs,
            'language' => $language,
            'engine' => (string) config('sandbox.provider', 'piston'),
        ]);
    }

    public static function matchesOutput(string $actual, string $expected): bool
    {
        $normActual = self::normalizeOutput($actual);
        $normExpected = self::normalizeOutput($expected);

        if ($normActual === $normExpected) {
            return true;
        }

        if (mb_strtolower($normActual) === mb_strtolower($normExpected)) {
            return true;
        }

        $actLines = array_values(array_filter(array_map('trim', explode("\n", $normActual)), fn ($l) => $l !== ''));
        $expLines = array_values(array_filter(array_map('trim', explode("\n", $normExpected)), fn ($l) => $l !== ''));

        if (count($expLines) > 0 && count($actLines) >= count($expLines)) {
            $trailingLines = array_slice($actLines, -count($expLines));
            $trailingJoined = implode("\n", $trailingLines);
            if ($trailingJoined === $normExpected || mb_strtolower($trailingJoined) === mb_strtolower($normExpected)) {
                return true;
            }
        }

        if (count($actLines) > 0 && count($expLines) === 1) {
            $lastLine = $actLines[count($actLines) - 1];
            if (str_ends_with(mb_strtolower($lastLine), mb_strtolower($expLines[0]))) {
                return true;
            }
        }

        if ($normActual !== '' && $normExpected !== '' && is_numeric($normActual) && is_numeric($normExpected)) {
            if (abs((float) $normActual - (float) $normExpected) < 0.0001) {
                return true;
            }
        }

        $actTokens = array_values(array_filter(preg_split('/\s+/', $normActual), fn ($t) => $t !== ''));
        $expTokens = array_values(array_filter(preg_split('/\s+/', $normExpected), fn ($t) => $t !== ''));
        if (count($actTokens) > 1 && count($actTokens) === count($expTokens)) {
            $allMatch = true;
            foreach ($actTokens as $i => $token) {
                $expToken = $expTokens[$i];
                if (mb_strtolower($token) === mb_strtolower($expToken)) {
                    continue;
                }
                if (is_numeric($token) && is_numeric($expToken) && abs((float) $token - (float) $expToken) < 0.0001) {
                    continue;
                }
                $allMatch = false;
                break;
            }
            if ($allMatch) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeOutput(string $text): string
    {
        $text = str_replace("\r", '', $text);
        $lines = explode("\n", $text);
        $trimmed = array_map(fn ($l) => rtrim($l, " \t"), $lines);

        return trim(implode("\n", $trimmed));
    }

    private function rateLimitKey(Request $request): string
    {
        $user = $request->user('jwt') ?: $request->user('sanctum') ?: $request->user();
        if ($user) {
            return 'code-exec:user:' . $user->getKey();
        }

        return 'code-exec:ip:' . $request->ip();
    }

    private function consumeDailyQuota(Request $request): bool
    {
        $dailyLimit = max(1, (int) config('sandbox.daily_quota', 300));
        $user = $request->user('jwt') ?: $request->user('sanctum') ?: $request->user();
        $identity = $user ? 'user:' . $user->getKey() : 'ip:' . $request->ip();
        $quotaKey = 'code-exec:daily:' . date('Y-m-d') . ":{$identity}";

        $current = (int) Cache::get($quotaKey, 0);
        if ($current >= $dailyLimit) {
            return false;
        }

        Cache::put($quotaKey, $current + 1, now()->endOfDay());

        return true;
    }
}
