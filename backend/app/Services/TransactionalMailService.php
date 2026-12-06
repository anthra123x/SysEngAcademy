<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

class TransactionalMailService
{
    /**
     * Envía un correo transaccional utilizando Resend REST API si está configurado,
     * o recurriendo al mailer estándar de Laravel como fallback.
     */
    public static function send(string $toEmail, string $subject, string $view, array $viewData = []): bool
    {
        $res = self::sendDetailed($toEmail, $subject, $view, $viewData);
        return $res['success'] ?? false;
    }

    public static function sendDetailed(string $toEmail, string $subject, string $view, array $viewData = []): array
    {
        $apiKey = trim((string) (config('services.resend.key') ?: env('RESEND_API_KEY', '')));

        $rawFrom = config('mail.from.address') ?: env('MAIL_FROM_ADDRESS');
        if (empty($rawFrom) || str_contains($rawFrom, 'example.com') || str_contains($rawFrom, 'localhost')) {
            $fromAddress = 'noreply@sysengacademy.site';
        } else {
            $fromAddress = trim($rawFrom);
        }

        $rawName = config('mail.from.name') ?: env('MAIL_FROM_NAME');
        if (empty($rawName) || strtolower(trim($rawName)) === 'laravel' || str_contains($rawName, 'API')) {
            $fromName = 'SysEng Academy';
        } else {
            $fromName = trim($rawName);
        }

        $lastError = null;
        $defaultMailer = config('mail.default', 'log');

        // 1. En entornos de test ('array') usar directamente el mailer de Laravel para no salir a red
        if ($defaultMailer === 'array') {
            try {
                Mail::send($view, $viewData, function ($message) use ($toEmail, $subject, $fromAddress, $fromName) {
                    $message->to($toEmail)
                        ->from($fromAddress, $fromName)
                        ->subject($subject);
                });
                return [
                    'success'  => true,
                    'provider' => 'array_mailer',
                    'id'       => null,
                ];
            } catch (Throwable $e) {
                return [
                    'success'  => false,
                    'provider' => 'array_mailer_failed',
                    'error'    => $e->getMessage(),
                ];
            }
        }

        // 2. Prioridad: Resend REST API (puerto 443 HTTPS)
        if ($apiKey !== '') {
            try {
                $html = view($view, $viewData)->render();

                $response = Http::withToken($apiKey)
                    ->timeout(12)
                    ->post('https://api.resend.com/emails', [
                        'from'    => "{$fromName} <{$fromAddress}>",
                        'to'      => [$toEmail],
                        'subject' => $subject,
                        'html'    => $html,
                    ]);

                if ($response->successful()) {
                    $id = $response->json('id');
                    logger()->info("TransactionalMailService: Correo enviado vía Resend a {$toEmail}. ID: {$id}");
                    return [
                        'success'  => true,
                        'provider' => 'resend',
                        'id'       => $id,
                    ];
                }

                $lastError = "Resend API ({$response->status()})";
                logger()->error("TransactionalMailService: Resend rechazo envío ({$response->status()}): " . $response->body());
            } catch (Throwable $e) {
                $lastError = 'Resend Exception: ' . $e->getMessage();
                logger()->error("TransactionalMailService: {$lastError}");
            }
        } elseif ($defaultMailer === 'resend' || app()->environment('production')) {
            $lastError = 'RESEND_API_KEY no configurada en el entorno.';
            logger()->error("TransactionalMailService: {$lastError}");
        }

        // En producción o si el mailer por defecto es 'log'/'resend', nunca reportar entrega falsa al fallar Resend
        if (in_array($defaultMailer, ['log', 'resend'], true) && (!empty($lastError) || app()->environment('production'))) {
            return [
                'success'  => false,
                'provider' => 'resend_failed',
                'id'       => null,
                'error'    => $lastError ?: 'No hay proveedor de correo transaccional activo.',
            ];
        }

        // 3. Fallback explícito solo si existe un mailer SMTP/SES configurado
        try {
            Mail::send($view, $viewData, function ($message) use ($toEmail, $subject, $fromAddress, $fromName) {
                $message->to($toEmail)
                    ->from($fromAddress, $fromName)
                    ->subject($subject);
            });
            return [
                'success'  => true,
                'provider' => 'laravel_mailer',
                'id'       => null,
            ];
        } catch (Throwable $e) {
            logger()->error("TransactionalMailService: Fallo en Mail::send para {$toEmail}: " . $e->getMessage());
            return [
                'success'  => false,
                'provider' => 'none',
                'error'    => $e->getMessage(),
            ];
        }
    }
}
