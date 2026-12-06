<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Ejecuta código en un sandbox externo aislado (Piston o Judge0).
 * Nunca ejecuta código de usuario mediante procesos locales del servidor API.
 */
class SandboxExecutorService
{
    /**
     * Lista los lenguajes disponibles contrastando contra los runtimes reales
     * reportados por el motor sandbox configurado (+ pseint local en navegador).
     *
     * @return array<int, array<string, mixed>>
     */
    public function availableLanguages(): array
    {
        $catalog = LanguageRegistry::all();
        $localOnly = array_values(array_filter($catalog, fn (array $lang) => ($lang['engine'] ?? '') === 'local'));

        $url = $this->engineUrl();
        if ($url === '') {
            return $localOnly;
        }

        $liveRuntimes = $this->fetchLiveRuntimes($url);
        if ($liveRuntimes === null) {
            return $localOnly;
        }

        return array_values(array_filter($catalog, function (array $lang) use ($liveRuntimes) {
            if (($lang['engine'] ?? '') === 'local') {
                return true;
            }

            $runtimeName = strtolower((string) ($lang['piston_runtime'] ?? $lang['id']));

            return isset($liveRuntimes[$runtimeName]);
        }));
    }

    public function isConfigured(): bool
    {
        return $this->engineUrl() !== '';
    }

    /**
     * Ejecuta código fuente contra el sandbox externo configurado.
     *
     * @return array{stdout: string, stderr: string, exit_code: int}
     *
     * @throws RuntimeException cuando el sandbox no está configurado o no responde.
     */
    public function execute(string $languageId, string $code, string $stdin = ''): array
    {
        $url = $this->engineUrl();
        if ($url === '') {
            throw new RuntimeException('El servicio sandbox de ejecución de código no está configurado.');
        }

        $langMeta = LanguageRegistry::get($languageId);
        if (!$langMeta || ($langMeta['engine'] ?? '') === 'local') {
            throw new RuntimeException("El lenguaje '{$languageId}' no requiere ejecución en sandbox remoto.");
        }

        $provider = strtolower((string) config('sandbox.provider', 'piston'));

        if ($provider === 'judge0') {
            return $this->executeWithJudge0($url, $langMeta, $code, $stdin);
        }

        return $this->executeWithPiston($url, $langMeta, $code, $stdin);
    }

    /**
     * @param  array<string, mixed>  $langMeta
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    private function executeWithPiston(string $baseUrl, array $langMeta, string $code, string $stdin): array
    {
        $endpoint = str_ends_with($baseUrl, '/execute') ? $baseUrl : "{$baseUrl}/execute";
        $runtime = (string) ($langMeta['piston_runtime'] ?? $langMeta['id']);
        $version = $this->resolveRuntimeVersion($baseUrl, $runtime, (string) ($langMeta['piston_version'] ?? '*'));

        $payload = [
            'language' => $runtime,
            'version' => $version,
            'files' => [
                [
                    'name' => $this->mainFileName((string) $langMeta['id']),
                    'content' => $code,
                ],
            ],
            'stdin' => $stdin,
            'run_timeout' => (int) config('sandbox.run_timeout_ms', 3000),
            'compile_timeout' => (int) config('sandbox.compile_timeout_ms', 10000),
            'run_memory_limit' => (int) config('sandbox.run_memory_limit_bytes', 134217728),
            'compile_memory_limit' => (int) config('sandbox.run_memory_limit_bytes', 134217728),
        ];

        try {
            $response = $this->httpClient()->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            Log::warning('Sandbox Piston unreachable: ' . $e->getMessage());
            throw new RuntimeException('El motor sandbox de ejecución no está disponible temporalmente.', 0, $e);
        }

        if ($response->failed()) {
            Log::warning("Sandbox Piston HTTP {$response->status()}: " . mb_substr($response->body(), 0, 300));
            $message = match ($response->status()) {
                400, 422 => 'El código o lenguaje enviado no pudo ser procesado por el sandbox.',
                429 => 'El motor sandbox alcanzó temporalmente su límite de solicitudes.',
                default => 'El motor sandbox de ejecución respondió con error.',
            };
            throw new RuntimeException($message);
        }

        $body = $response->json();
        if (!is_array($body)) {
            throw new RuntimeException('Respuesta inválida del motor sandbox.');
        }

        $compile = $body['compile'] ?? null;
        if (is_array($compile) && (int) ($compile['code'] ?? 0) !== 0) {
            return [
                'stdout' => mb_substr((string) ($compile['stdout'] ?? ''), 0, 32768),
                'stderr' => mb_substr((string) (($compile['stderr'] ?? '') ?: ($compile['output'] ?? 'Error de compilación.')), 0, 32768),
                'exit_code' => (int) ($compile['code'] ?? 1),
            ];
        }

        $run = $body['run'] ?? [];
        $stderr = (string) ($run['stderr'] ?? '');
        if (($run['signal'] ?? null) === 'SIGKILL' && $stderr === '') {
            $stderr = '[Tiempo o memoria límite excedido en el sandbox.]';
        }

        return [
            'stdout' => mb_substr((string) ($run['stdout'] ?? ''), 0, 32768),
            'stderr' => mb_substr($stderr, 0, 32768),
            'exit_code' => (int) ($run['code'] ?? ($run['signal'] ? 137 : 0)),
        ];
    }

    /**
     * @param  array<string, mixed>  $langMeta
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    private function executeWithJudge0(string $baseUrl, array $langMeta, string $code, string $stdin): array
    {
        $languageId = (int) ($langMeta['judge0_id'] ?? 0);
        if ($languageId <= 0) {
            throw new RuntimeException('El lenguaje seleccionado no está habilitado en Judge0.');
        }

        $endpoint = "{$baseUrl}/submissions?base64_encoded=false&wait=true";

        try {
            $response = $this->httpClient()->post($endpoint, [
                'language_id' => $languageId,
                'source_code' => $code,
                'stdin' => $stdin,
                'cpu_time_limit' => max(1, (int) ceil(((int) config('sandbox.run_timeout_ms', 3000)) / 1000)),
                'memory_limit' => (int) round(((int) config('sandbox.run_memory_limit_bytes', 134217728)) / 1024),
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Sandbox Judge0 unreachable: ' . $e->getMessage());
            throw new RuntimeException('El motor sandbox de ejecución no está disponible temporalmente.', 0, $e);
        }

        if ($response->failed()) {
            Log::warning("Sandbox Judge0 HTTP {$response->status()}: " . mb_substr($response->body(), 0, 300));
            throw new RuntimeException('El motor sandbox de ejecución respondió con error.');
        }

        $body = $response->json() ?? [];
        $statusId = (int) ($body['status']['id'] ?? 3);
        $compileOut = (string) ($body['compile_output'] ?? '');
        $stderr = (string) ($body['stderr'] ?? '');
        $stdout = (string) ($body['stdout'] ?? '');

        if ($compileOut !== '') {
            return [
                'stdout' => mb_substr($stdout, 0, 32768),
                'stderr' => mb_substr($compileOut, 0, 32768),
                'exit_code' => 1,
            ];
        }

        $exitCode = ($statusId === 3) ? 0 : max(1, (int) ($body['exit_code'] ?? $statusId));

        return [
            'stdout' => mb_substr($stdout, 0, 32768),
            'stderr' => mb_substr($stderr ?: (string) ($body['message'] ?? ''), 0, 32768),
            'exit_code' => $exitCode,
        ];
    }

    /**
     * Consulta los runtimes realmente instalados en el sandbox (caché 5 min).
     *
     * @return array<string, string>|null Mapa lowercase runtime -> versión disponible
     */
    private function fetchLiveRuntimes(string $baseUrl): ?array
    {
        $cacheKey = 'sandbox.runtimes.' . md5($baseUrl . '|' . config('sandbox.provider', 'piston'));

        return Cache::remember($cacheKey, 300, function () use ($baseUrl) {
            $provider = strtolower((string) config('sandbox.provider', 'piston'));
            $rootUrl = preg_replace('#/execute$#', '', $baseUrl);

            try {
                if ($provider === 'judge0') {
                    $res = $this->httpClient()->timeout(5)->get("{$rootUrl}/languages");
                    if ($res->failed() || !is_array($res->json())) {
                        return null;
                    }
                    $map = [];
                    foreach ($res->json() as $item) {
                        if (!empty($item['name'])) {
                            $name = strtolower(explode(' ', (string) $item['name'])[0]);
                            $map[$name] = (string) ($item['id'] ?? '');
                        }
                    }

                    return $map;
                }

                $res = $this->httpClient()->timeout(5)->get("{$rootUrl}/runtimes");
                if ($res->failed() || !is_array($res->json())) {
                    return null;
                }

                $map = [];
                foreach ($res->json() as $item) {
                    $lang = strtolower((string) ($item['language'] ?? ''));
                    if ($lang !== '' && !isset($map[$lang])) {
                        $map[$lang] = (string) ($item['version'] ?? '*');
                    }
                    foreach ((array) ($item['aliases'] ?? []) as $alias) {
                        $aliasLower = strtolower((string) $alias);
                        if ($aliasLower !== '' && !isset($map[$aliasLower])) {
                            $map[$aliasLower] = (string) ($item['version'] ?? '*');
                        }
                    }
                }

                return $map;
            } catch (\Throwable $e) {
                Log::warning('Sandbox runtimes check failed: ' . $e->getMessage());

                return null;
            }
        });
    }

    private function resolveRuntimeVersion(string $baseUrl, string $runtime, string $fallback): string
    {
        $live = $this->fetchLiveRuntimes($baseUrl);
        $key = strtolower($runtime);
        if (is_array($live) && isset($live[$key]) && $live[$key] !== '') {
            return $live[$key];
        }

        return $fallback !== '' ? $fallback : '*';
    }

    private function engineUrl(): string
    {
        return rtrim((string) config('sandbox.url', ''), '/');
    }

    private function httpClient(): PendingRequest
    {
        $client = Http::timeout((int) config('sandbox.timeout_seconds', 12))
            ->acceptJson();

        $apiKey = trim((string) config('sandbox.api_key', ''));
        if ($apiKey !== '') {
            $client = $client->withHeaders([
                'Authorization' => "Bearer {$apiKey}",
                'X-Auth-Token' => $apiKey,
            ]);
        }

        return $client;
    }

    private function mainFileName(string $language): string
    {
        return match ($language) {
            'php' => 'main.php',
            'python' => 'main.py',
            'javascript' => 'main.js',
            'typescript' => 'main.ts',
            'c' => 'main.c',
            'cpp' => 'main.cpp',
            'csharp' => 'Program.cs',
            'go' => 'main.go',
            'rust' => 'main.rs',
            'java' => 'Main.java',
            'sql' => 'main.sql',
            default => 'main.txt',
        };
    }
}
