<?php

use App\Http\Controllers\Api\AiChatController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CodeExecutionController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\CourseReviewController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\ForumController;
use App\Http\Controllers\Api\GitHubSyncController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\LeaderboardController;
use App\Http\Controllers\Api\LearningPathController;
use App\Http\Controllers\Api\LessonController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SocialAuthController;
use App\Http\Controllers\Api\TeacherController;
use Illuminate\Support\Facades\Route;

// Readiness check: verifica PostgreSQL (y Redis si CACHE_STORE=redis) devolviendo 503 ante degradación
Route::match(['GET', 'HEAD'], '/health', function () {
    $dbOk = false;
    try {
        \Illuminate\Support\Facades\DB::select('SELECT 1');
        $dbOk = true;
    } catch (\Throwable) {}

    $cacheDriver = config('cache.default');
    $cacheOk = true;
    if ($cacheDriver === 'redis') {
        $cacheOk = false;
        try {
            \Illuminate\Support\Facades\Redis::connection()->ping();
            $cacheOk = true;
        } catch (\Throwable) {}
    }

    $healthy = $dbOk && $cacheOk;

    return response()->json([
        'status' => $healthy ? 'ok' : 'degraded',
        'service' => 'SysEng Academy API',
        'database' => $dbOk ? 'connected' : 'error',
        'cache' => $cacheOk ? $cacheDriver : 'error',
        'timestamp' => now()->timestamp,
    ], $healthy ? 200 : 503);
})->middleware('throttle:60,1');

// Liveness check rápido sin consultar dependencias externas
Route::match(['GET', 'HEAD'], '/ping', fn () => response('pong', 200, ['Content-Type' => 'text/plain']))->middleware('throttle:60,1');

Route::match(['GET', 'HEAD'], '/cron/keep-alive', function () {
    $dbOk = false;
    try {
        \Illuminate\Support\Facades\DB::select('SELECT 1');
        $dbOk = true;
    } catch (\Throwable) {}

    return response()->json([
        'status' => $dbOk ? 'alive' : 'degraded',
        'database' => $dbOk ? 'warm' : 'error',
        'timestamp' => now()->timestamp,
    ], $dbOk ? 200 : 503);
})->middleware('throttle:60,1');

Route::get('/auth/{provider}/redirect', [SocialAuthController::class, 'redirect'])->whereIn('provider', ['google', 'github'])->middleware('throttle:20,1');
Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'callback'])->whereIn('provider', ['google', 'github'])->middleware('throttle:30,1');
Route::post('/auth/{provider}/callback', [SocialAuthController::class, 'callback'])->whereIn('provider', ['google', 'github'])->middleware('throttle:30,1');
Route::post('/auth/{provider}/exchange', [SocialAuthController::class, 'exchange'])->whereIn('provider', ['google', 'github'])->middleware('throttle:20,1');
Route::post('/auth/refresh', [AuthController::class, 'refresh'])->middleware('throttle:30,1');
Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('throttle:30,1');
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:15,1');
Route::post('/auth/register/request-code', [AuthController::class, 'requestRegistrationCode'])->middleware('throttle:15,1');
Route::post('/auth/register/confirm', [AuthController::class, 'confirmRegistration'])->middleware('throttle:15,1');
Route::post('/auth/register/resend-code', [AuthController::class, 'resendRegistrationCode'])->middleware('throttle:6,1');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
Route::post('/auth/verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:15,1');
Route::post('/auth/resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:6,1');
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:6,1');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

Route::get('/home', [HomeController::class, 'show']);
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/learning-paths', [LearningPathController::class, 'index']);
Route::get('/learning-paths/{slug}', [LearningPathController::class, 'show']);
Route::get('/courses', [CourseController::class, 'index']);
Route::get('/courses/{slug}', [CourseController::class, 'show']);
Route::get('/courses/{slug}/reviews', [CourseReviewController::class, 'index']);
Route::get('/lessons/{slug}', [LessonController::class, 'show']);
Route::get('/courses/{course}/forum', [ForumController::class, 'index']);
Route::get('/forum/posts/{id}', [ForumController::class, 'show']);
Route::get('/leaderboard', [LeaderboardController::class, 'index']);

// Catálogo público de lenguajes soportados por la plataforma/sandbox
Route::get('/languages', [CodeExecutionController::class, 'languages'])->middleware('throttle:60,1');

// Protected routes: JWT stateless primero (sin consulta a BD), con
// fallback a Sanctum para tokens legados / tests + límite por cuenta/usuario.
Route::middleware(['auth:jwt,sanctum', 'throttle:api-user'])->group(function () {
    // Ejecución de código aislada en sandbox externo (autenticado + cuota por usuario)
    Route::post('/code/execute', [CodeExecutionController::class, 'execute'])->middleware('throttle:30,1');
    // Evaluación asistida por IA (autenticado, rate limited)
    Route::post('/ai/evaluate-challenge', [AiChatController::class, 'evaluateChallenge'])->middleware('throttle:15,1');
    Route::post('/ai/quiz-feedback', [AiChatController::class, 'quizFeedback'])->middleware('throttle:15,1');

    // CodeLab (Retos & Sandbox Comunitario - Exclusivo para estudiantes autenticados)
    Route::get('/codelab/challenges', [\App\Http\Controllers\Api\CodelabController::class, 'index']);
    Route::get('/codelab/challenges/{slug}', [\App\Http\Controllers\Api\CodelabController::class, 'show']);
    Route::post('/codelab/challenges', [\App\Http\Controllers\Api\CodelabController::class, 'store'])->middleware('throttle:15,1');
    Route::post('/codelab/challenges/{id}/vote', [\App\Http\Controllers\Api\CodelabController::class, 'vote'])->middleware('throttle:30,1');
    Route::get('/codelab/challenges/{id}/comments', [\App\Http\Controllers\Api\CodelabController::class, 'getComments']);
    Route::post('/codelab/challenges/{id}/comments', [\App\Http\Controllers\Api\CodelabController::class, 'storeComment'])->middleware('throttle:30,1');
    Route::post('/codelab/challenges/{id}/submit', [\App\Http\Controllers\Api\CodelabController::class, 'submit'])->middleware('throttle:20,1');
    Route::get('/codelab/stats', [\App\Http\Controllers\Api\CodelabController::class, 'stats']);
    Route::get('/codelab/stream', [\App\Http\Controllers\Api\CodelabController::class, 'stream']);
    Route::post('/codelab/generate-ai-challenge', [\App\Http\Controllers\Api\CodelabController::class, 'generateAiChallenge'])->middleware('throttle:10,1');

    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/test-email', [AuthController::class, 'testEmail'])->middleware('throttle:6,1');
    Route::post('/auth/confirm-test-email', [AuthController::class, 'confirmTestEmail'])->middleware('throttle:10,1');
    Route::get('/auth/social/status', [SocialAuthController::class, 'status']);
    Route::delete('/auth/social/{provider}', [SocialAuthController::class, 'disconnect'])->whereIn('provider', ['google', 'github']);
    Route::get('/github/status', [GitHubSyncController::class, 'status']);
    Route::post('/github/sync', [GitHubSyncController::class, 'sync'])->middleware('throttle:20,1');
    Route::get('/profile/summary', [ProfileController::class, 'show']);

    // Notificaciones de usuario (Bandeja / Campanita)
    Route::get('/notifications', [\App\Http\Controllers\Api\NotificationController::class, 'index']);
    Route::patch('/notifications/{id}/read', [\App\Http\Controllers\Api\NotificationController::class, 'markAsRead']);
    Route::post('/notifications/mark-all-read', [\App\Http\Controllers\Api\NotificationController::class, 'markAllAsRead']);
    Route::delete('/notifications/{id}', [\App\Http\Controllers\Api\NotificationController::class, 'destroy']);

    Route::get('/enrollments', [EnrollmentController::class, 'index']);
    Route::post('/enrollments', [EnrollmentController::class, 'store']);

    Route::post('/lessons/{lesson}/complete', [LessonController::class, 'complete']);
    Route::post('/lessons/{lesson}/quiz/attempt', [LessonController::class, 'attempt']);
    Route::post('/lessons/sync-guest-progress', [LessonController::class, 'syncGuestProgress']);

    // Calificaciones y Reseñas
    Route::post('/courses/{slug}/reviews', [CourseReviewController::class, 'store']);
    Route::delete('/courses/{slug}/reviews', [CourseReviewController::class, 'destroy']);

    // Forum protected routes
    Route::post('/courses/{course}/forum', [ForumController::class, 'store']);
    Route::post('/forum/posts/{id}/replies', [ForumController::class, 'storeReply']);
    Route::post('/forum/posts/{id}/upvote', [ForumController::class, 'upvotePost']);
    Route::post('/forum/replies/{id}/solution', [ForumController::class, 'markSolution']);

    Route::post('/ai/ask', [AiChatController::class, 'ask']);
    Route::post('/ai/practice', [AiChatController::class, 'practice']);

    Route::get('/ai/conversations', [AiChatController::class, 'conversations']);
    Route::post('/ai/conversations', [AiChatController::class, 'store']);
    Route::get('/ai/conversations/{conversation}', [AiChatController::class, 'show']);
    Route::post('/ai/conversations/{conversation}/message', [AiChatController::class, 'message']);
    Route::post('/ai/conversations/{conversation}/stream', [AiChatController::class, 'streamMessage']);

    // Evaluación diagnóstica con IA
    Route::get('/ai/diagnostic', [\App\Http\Controllers\Api\DiagnosticController::class, 'getSavedDiagnostic']);
    Route::post('/ai/diagnostic', [\App\Http\Controllers\Api\DiagnosticController::class, 'evaluate']);

    Route::get('/profile/feedbacks', [ProfileController::class, 'feedbacks']);
    Route::post('/student/feedbacks/{id}/remediate', [ProfileController::class, 'remediateFeedback']);
    Route::post('/student/feedbacks/{id}/dismiss', [ProfileController::class, 'dismissFeedback']);
    Route::post('/student/feedbacks/clear-resolved', [ProfileController::class, 'clearResolvedFeedbacks']);

    // Teacher & Admin Dashboard routes
    Route::prefix('teacher')->middleware('teacher.admin')->group(function () {
        Route::get('/overview', [TeacherController::class, 'overview']);
        Route::get('/students', [TeacherController::class, 'students']);
        Route::get('/students/{id}', [TeacherController::class, 'studentDetail']);
        Route::patch('/students/{id}', [TeacherController::class, 'updateStudent']);
        Route::delete('/students/{id}', [TeacherController::class, 'deleteStudent']);
        Route::post('/students/{id}/feedback', [TeacherController::class, 'sendFeedback']);
        Route::get('/students/{id}/feedbacks', [TeacherController::class, 'listFeedbacks']);
        Route::post('/send-digest', [TeacherController::class, 'sendProgressDigest']);
    });
});
