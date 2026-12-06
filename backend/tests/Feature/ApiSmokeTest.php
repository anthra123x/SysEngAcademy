<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Smoke tests de regresión para la API pública y autenticación.
 *
 * Nota: usan la BD pgsql del entorno (sin RefreshDatabase) para no
 * destruir los datos sembrados. Los writes se revierten con transacciones.
 * Requiere haber ejecutado `php artisan migrate --seed` previamente.
 */
class ApiSmokeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        User::updateOrCreate(
            ['email' => 'estudiante@sysengacademy.dev'],
            [
                'name' => 'Estudiante Demo',
                'password' => bcrypt('estudiante1234'),
                'role' => 'student',
                'email_verified_at' => now(),
            ]
        );
    }

    public function test_endpoints_publicos_responden(): void
    {
        $this->getJson('/api/categories')->assertOk();
        $this->getJson('/api/courses')->assertOk();
        $this->getJson('/api/learning-paths')->assertOk();
    }

    public function test_detalle_curso_expone_contenido(): void
    {
        $response = $this->getJson('/api/courses/introduccion-programacion');

        $response->assertOk()
            ->assertJsonPath('title', 'Introducción a la Programación')
            ->assertJsonPath('is_published', true);
    }

    public function test_rutas_protegidas_requieren_autenticacion(): void
    {
        $this->getJson('/api/enrollments')->assertUnauthorized();
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->getJson('/api/ai/conversations')->assertUnauthorized();
    }

    public function test_login_establece_cookies_httponly_y_usuario(): void
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'estudiante@sysengacademy.dev',
            'password' => 'estudiante1234',
        ]);

        $response->assertOk()
            ->assertJsonMissingPath('token')
            ->assertJsonStructure(['authenticated', 'user' => ['id', 'email', 'role']])
            ->assertJsonPath('authenticated', true)
            ->assertJsonPath('user.email', 'estudiante@sysengacademy.dev')
            ->assertCookie('syseng_token')
            ->assertCookie('syseng_refresh');
    }

    public function test_registro_crea_usuario_y_emite_cookies_httponly(): void
    {
        $email = 'nuevo'.uniqid().'@sysengacademy.dev';

        // 1. Paso 1: Solicitar código de activación
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Nuevo Estudiante',
            'email' => $email,
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
        ]);

        $response->assertOk()
            ->assertJsonPath('requires_verification', true);

        // 2. Paso 2: Confirmar código de activación y emitir cookies HttpOnly
        $code = \Illuminate\Support\Facades\Cache::get("email_verify_code_" . strtolower($email));
        $confirm = $this->postJson('/api/auth/register/confirm', [
            'email' => $email,
            'code'  => $code,
        ]);

        $confirm->assertCreated()
            ->assertJsonMissingPath('token')
            ->assertJsonStructure(['authenticated', 'user' => ['id', 'email', 'role']])
            ->assertJsonPath('authenticated', true)
            ->assertJsonPath('user.role', 'student')
            ->assertCookie('syseng_token')
            ->assertCookie('syseng_refresh');

        $this->assertDatabaseHas('users', ['email' => $email]);
    }

    public function test_inscripcion_y_progreso_flujo_completo(): void
    {
        $user = User::where('email', 'estudiante@sysengacademy.dev')->firstOrFail();
        $courseId = 1; // Introducción a la Programación (sembrado)

        // Inscribirse
        Sanctum::actingAs($user);
        $this->postJson('/api/enrollments', ['course_id' => $courseId])
            ->assertCreated();

        // Completar una lección y comprobar progreso
        $lessonId = 1;
        $this->postJson("/api/lessons/{$lessonId}/complete")
            ->assertOk()
            ->assertJsonPath('progress_percent', fn ($val) => $val > 0);
    }

    public function test_home_agrega_contenido_publico_en_una_llamada(): void
    {
        $this->getJson('/api/home')
            ->assertOk()
            ->assertJsonStructure([
                'categories',
                'learning_paths' => ['data'],
                'courses' => ['data'],
            ]);
    }

    public function test_jwt_permite_rutas_protegidas_y_logout_lo_revoca(): void
    {
        $login = $this->postJson('/api/auth/login', [
            'email' => 'estudiante@sysengacademy.dev',
            'password' => 'estudiante1234',
        ])->assertOk();

        $accessCookie = $login->getCookie('syseng_token', false);
        $this->assertNotNull($accessCookie);
        $this->assertTrue($accessCookie->isHttpOnly());
        $token = $accessCookie->getValue();

        // El token es un JWT (3 segmentos separados por punto)
        $this->assertSame(3, count(explode('.', $token)));

        // Funciona vía cookie HttpOnly
        $this->withCredentials()
            ->withUnencryptedCookie('syseng_token', $token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('role', 'student');

        // Funciona vía Bearer (clientes API) y logout lo revoca en blacklist
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertCookieExpired('syseng_token')
            ->assertCookieExpired('syseng_refresh');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }
}
