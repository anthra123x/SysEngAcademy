<?php

namespace Database\Seeders;

use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $adminEmail = strtolower(trim((string) env('SEED_ADMIN_EMAIL', 'admin@sysengacademy.site')));
        $configuredPassword = (string) env('SEED_ADMIN_PASSWORD', '');
        $password = $configuredPassword !== '' ? $configuredPassword : Str::random(32);

        // 1. Docente / Administrador Principal (sin credenciales hardcodeadas en repositorio)
        $teacher = User::firstOrCreate(['email' => $adminEmail], [
            'name'              => env('SEED_ADMIN_NAME', 'Administrador Académico'),
            'password'          => Hash::make($password),
            'role'              => 'admin',
            'email_verified_at' => now(),
        ]);

        // 2. Asignar cursos sin instructor al docente administrador
        Course::whereNull('instructor_id')->update(['instructor_id' => $teacher->id]);
    }
}
