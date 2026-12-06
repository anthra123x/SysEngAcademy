<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\DTOs\LoginDTO;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Users\Services\StudentProfileService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class ModularMonolithArchitectureTest extends TestCase
{
    use DatabaseTransactions;

    private string $teacherEmail;
    private string $teacherPassword;
    private string $studentEmail;
    private string $studentPassword;
    private User $teacherUser;
    private User $studentUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacherEmail = 'docente_test_' . Str::lower(Str::random(6)) . '@sysengacademy.test';
        $this->teacherPassword = 'Tch!' . Str::random(14);
        $this->studentEmail = 'estudiante_test_' . Str::lower(Str::random(6)) . '@sysengacademy.test';
        $this->studentPassword = 'Std!' . Str::random(14);

        $this->teacherUser = User::create([
            'name' => 'Docente Test',
            'email' => $this->teacherEmail,
            'password' => bcrypt($this->teacherPassword),
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        $this->studentUser = User::create([
            'name' => 'Estudiante Demo',
            'email' => $this->studentEmail,
            'password' => bcrypt($this->studentPassword),
            'role' => 'student',
            'email_verified_at' => now(),
        ]);
    }

    /**
     * Verifica que el servicio modular AuthService autentica correctamente al docente.
     */
    public function test_modular_auth_service_authenticates_teacher(): void
    {
        $authService = app(AuthService::class);
        $dto = LoginDTO::fromArray([
            'email'    => $this->teacherEmail,
            'password' => $this->teacherPassword,
        ]);

        $result = $authService->login($dto);

        $this->assertArrayHasKey('user', $result);
        $this->assertArrayHasKey('token', $result);
        $this->assertEquals($this->teacherEmail, $result['user']->email);
        $this->assertContains($result['user']->role, ['admin', 'instructor']);
    }

    /**
     * Verifica que el servicio modular AuthService autentica al estudiante demo.
     */
    public function test_modular_auth_service_authenticates_student_demo(): void
    {
        $authService = app(AuthService::class);
        $dto = LoginDTO::fromArray([
            'email'    => $this->studentEmail,
            'password' => $this->studentPassword,
        ]);

        $result = $authService->login($dto);

        $this->assertArrayHasKey('user', $result);
        $this->assertArrayHasKey('token', $result);
        $this->assertEquals($this->studentEmail, $result['user']->email);
        $this->assertEquals('student', $result['user']->role);
    }

    /**
     * Verifica que credenciales incorrectas son rechazadas limpiamente.
     */
    public function test_modular_auth_service_rejects_invalid_credentials(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $authService = app(AuthService::class);
        $dto = LoginDTO::fromArray([
            'email'    => $this->studentEmail,
            'password' => 'wrong_' . Str::random(12),
        ]);

        $authService->login($dto);
    }

    /**
     * Verifica el endpoint HTTP /api/auth/login.
     */
    public function test_http_login_endpoint(): void
    {
        $response = $this->postJson('/api/auth/login', [
            'email'    => $this->studentEmail,
            'password' => $this->studentPassword,
        ]);

        $response->assertStatus(200)
            ->assertJsonMissingPath('token')
            ->assertJsonStructure(['user' => ['id', 'name', 'email', 'role'], 'authenticated'])
            ->assertCookie('syseng_token');
    }

    /**
     * Verifica que un estudiante NO pueda acceder al panel docente (403 Forbidden).
     */
    public function test_student_cannot_access_teacher_overview(): void
    {
        $response = $this->actingAs($this->studentUser, 'sanctum')
            ->getJson('/api/teacher/overview');

        $response->assertStatus(403);
    }

    /**
     * Verifica que el docente SÍ pueda acceder al panel docente (200 OK con estadísticas).
     */
    public function test_teacher_can_access_teacher_overview_and_students(): void
    {
        $response = $this->actingAs($this->teacherUser, 'sanctum')
            ->getJson('/api/teacher/overview');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'stats' => ['total_students', 'total_courses', 'total_completions', 'total_enrollments'],
                'recent_activity',
                'popular_courses',
            ]);

        $studentsResponse = $this->actingAs($this->teacherUser, 'sanctum')
            ->getJson('/api/teacher/students');

        $studentsResponse->assertStatus(200);
    }

    /**
     * Verifica el endpoint /api/profile/summary para el perfil de estudiante.
     */
    public function test_student_profile_summary_endpoint(): void
    {
        $response = $this->actingAs($this->studentUser, 'sanctum')
            ->getJson('/api/profile/summary');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'user' => ['id', 'name', 'email', 'role'],
                'stats' => ['enrolled_courses_count', 'completed_courses_count', 'xp', 'level', 'rank_title'],
                'enrollments',
            ]);
    }
}
