# SysEng Academy

Plataforma educativa interactiva para Ingeniería de Software con rutas de aprendizaje guiadas, lecciones prácticas, editor CodeMirror en vivo, retos algorítmicos en CodeLab, evaluación por sandbox externo y asistente de IA integrado del lado servidor.

---

## 1. Arquitectura y flujo de datos

El frontend Angular se sirve desde Vercel (`www.sysengacademy.site`) y enruta de forma transparente las peticiones `/api/*` hacia el backend Laravel en Render mediante rewrites same-origin. Esto permite operar con cookies `HttpOnly` + `SameSite=Lax` sin exponer JWTs ni credenciales en el navegador.

```mermaid
flowchart LR
    B[Navegador / Angular 22 SPA] -->|HTTPS /| V[Vercel Edge CDN + CSP]
    B -->|HTTPS same-origin /api/*| P[Vercel Rewrite Proxy]
    P -->|HTTPS| R[Render Docker: Nginx + PHP-FPM 8.4 + Supervisord]
    R -->|PDO SSL| PG[(PostgreSQL: Neon Prod / Local & CI)]
    R -->|phpredis| RD[(Redis Cache / Rate Limit)]
    R -->|HTTPS| SB[Sandbox Externo: Piston v2 / Judge0]
    R -->|HTTPS Bearer| AI[OpenRouter AI API]
    R -->|HTTPS API| ML[Resend Transactional Mail]
```

Detalles operativos adicionales y runbooks de seguridad se encuentran en [Manual de Arquitectura y Seguridad](docs/SECURITY_AND_ARCHITECTURE_MANUAL.md).

---

## 2. Stack tecnológico

| Capa | Tecnología | Versión / Configuración |
| --- | --- | --- |
| Frontend | Angular, TypeScript, RxJS, Zone.js | Angular `^22.2.0`, TypeScript `~6.0.2`, RxJS `~7.8.0` |
| Editor e UI | CodeMirror 6, Three.js, Lucide Angular | CodeMirror `^6.0.2`, Three.js `^0.186.1`, Lucide `^1.0.0` |
| Toolchain JS | Bun | `bun@1.4.2` (`frontend/bun.lock`) |
| Backend | PHP, Laravel Framework, PHP-JWT, Socialite | PHP `^8.3` (Docker `8.4`), Laravel `^13.17`, `firebase/php-jwt ^7.2`, `laravel/socialite ^5.31` |
| Base de datos | PostgreSQL | Neon (producción con `DB_SSLMODE=require`), PostgreSQL 16 (local y CI) |
| Caché / Colas | Redis / Database Queue + Supervisord | `phpredis`, `CACHE_STORE=redis` cuando existe `REDIS_URL` |
| Sandbox de código | Motor externo Piston v2 o Judge0 | Configurado vía `SANDBOX_ENGINE_URL` (`pseint` interpretado en cliente) |
| Despliegue y CI | Vercel, Render Docker, GitHub Actions | `vercel.json`, `render.yaml`, `.github/workflows/ci.yml` |

---

## 3. Estructura del repositorio

```text
.
├── .github/workflows/          # CI (ci.yml) y sonda manual de disponibilidad (keep-alive.yml)
├── backend/                    # API Laravel 13 (monolito modular + Nginx/PHP-FPM/Supervisord Docker)
│   ├── app/
│   │   ├── Auth/               # JwtGuard (lectura cookie HttpOnly / Bearer + revocación)
│   │   ├── Http/               # Controladores API y middleware (EnforceCookieCsrfOrigin, roles)
│   │   ├── Modules/            # Módulos de dominio (Auth, Academy, Performance)
│   │   ├── Services/           # AuthTokenService, SandboxExecutorService, AiService, LanguageRegistry, etc.
│   │   └── Support/            # DatabaseSafetyGuard (aislamiento contra Neon en local/testing)
│   ├── config/                 # cors.php, sandbox.php, auth.php, cache.php, logging.php, services.php
│   ├── database/               # 34 migraciones y seeders idempotentes
│   ├── docker/                 # entrypoint.sh, nginx.conf, supervisord.conf, run-worker.sh, run-scheduler.sh
│   ├── routes/api.php          # Contratos REST y SSE
│   └── tests/                  # Suite PHPUnit (Unit y Feature) sobre PostgreSQL aislado
├── docs/                       # Manual de arquitectura/seguridad y análisis de hallazgos
├── frontend/                   # SPA Angular 22 + proxy local (proxy.conf.json) + scripts públicos CSP
│   ├── public/                 # analytics-init.js, sw-register.js (sin inline scripts)
│   └── src/app/
│       ├── core/               # Servicios (api, auth, ai-chat, code-execution), guards e interceptores
│       └── features/           # home, learning-paths, courses, codelab, profile, teacher, onboarding, auth
├── Dockerfile                  # Imagen unificada raíz para despliegue Docker
├── render.yaml                 # Servicio web Render, preDeployCommand y healthCheckPath
└── vercel.json                 # Rewrite /api/* -> backend + headers CSP y caché estática
```

---

## 4. Requisitos previos

- **Bun** `1.4.2+`
- **PHP** `8.3+` (probado en `8.4` / `8.5`) con extensiones `pdo_pgsql`, `pgsql`, `mbstring`, `openssl`, `curl`, `zip` (y `redis`/`phpredis` si se usa Redis)
- **Composer** `2.x`
- **PostgreSQL** `16+` local (se recomienda bases separadas para desarrollo y pruebas, p. ej. `syseng_academy` y `syseng_academy_test`)
- **Docker** (opcional para construir la imagen de producción y verificar el contenedor)

---

## 5. Variables de entorno

Plantilla base en [backend/.env.example](backend/.env.example). Variables críticas para ejecución y despliegue:

| Variable | Tipo | Obligatoria | Descripción | Ejemplo seguro |
| --- | --- | --- | --- | --- |
| `APP_ENV` | string | Sí | Entorno de ejecución Laravel | `local` / `production` |
| `APP_KEY` | string | Sí | Clave de cifrado y firma HMAC de Laravel | `base64:clave-generada-localmente` |
| `APP_URL` | string | Sí | URL base del servicio backend | `http://localhost:8000` |
| `FRONTEND_URL` | string | Sí | Origen público del SPA para redirecciones y CSRF | `http://localhost:4200` |
| `DB_CONNECTION` | string | Sí | Driver de base de datos | `pgsql` |
| `DB_HOST` | string | Sí | Host PostgreSQL (Neon en prod, local en dev) | `127.0.0.1` |
| `DB_PORT` | int | Sí | Puerto PostgreSQL | `5432` |
| `DB_DATABASE` | string | Sí | Nombre de la base de datos | `syseng_academy` |
| `DB_USERNAME` | string | Sí | Usuario PostgreSQL | `postgres` |
| `DB_PASSWORD` | string | Sí | Contraseña PostgreSQL | `reemplazar-por-secreto-local` |
| `DB_SSLMODE` | string | En prod | Modo TLS hacia PostgreSQL | `require` |
| `JWT_SECRET` | string | Sí | Secreto de firma HS256 para JWT y OAuth state | `reemplazar-por-hex-de-64-bytes` |
| `JWT_TTL` | int | No | Duración del access token en minutos | `60` |
| `JWT_REFRESH_TTL` | int | No | Duración del refresh token en minutos | `10080` |
| `CORS_ALLOWED_ORIGINS` | csv | Sí | Lista blanca de orígenes CORS y CSRF | `http://localhost:4200,https://www.sysengacademy.site` |
| `TRUSTED_PROXIES` | csv | En prod | Subredes o IPs de proxy confiables | `10.0.0.0/8,172.16.0.0/12,192.168.0.0/16` |
| `SANDBOX_ENGINE_PROVIDER` | string | Sí | Motor de sandbox remoto (`piston` o `judge0`) | `piston` |
| `SANDBOX_ENGINE_URL` | url | Sí | Endpoint base del sandbox externo | `https://emkc.org/api/v2/piston` |
| `SANDBOX_API_KEY` | string | Depende | Token Bearer opcional del sandbox externo | `reemplazar-si-aplica` |
| `SANDBOX_TIMEOUT_SECONDS` | int | No | Timeout por petición al sandbox | `12` |
| `SANDBOX_MAX_TEST_CASES` | int | No | Tope de casos de prueba por ejecución | `20` |
| `AI_PROVIDER` | string | Sí | Proveedor IA (`openrouter`, `openai`, `gemini`, `anthropic`) | `openrouter` |
| `AI_API_KEY` | string | Sí | Clave API del proveedor IA (solo backend) | `reemplazar-por-api-key` |
| `RESEND_API_KEY` | string | En prod | Clave API de correo transaccional Resend | `reemplazar-por-api-key` |
| `SEED_ADMIN_EMAIL` | string | Solo seed | Correo del usuario administrador inicial | `admin@sysengacademy.site` |
| `SEED_ADMIN_PASSWORD` | string | Solo seed | Contraseña inicial para `UserSeeder` | `reemplazar-por-clave-fuerte` |
| `GITHUB_CLIENT_ID` / `SECRET` | string | En OAuth | Credenciales OAuth GitHub | `reemplazar-por-credencial` |
| `GOOGLE_CLIENT_ID` / `SECRET` | string | En OAuth | Credenciales OAuth Google | `reemplazar-por-credencial` |

---

## 6. Instalación y ejecución

### Desarrollo local

1. **Provisionar PostgreSQL local (desarrollo y pruebas aisladas)**:
   ```sql
   CREATE USER syseng WITH PASSWORD 'tu-clave-local';
   CREATE DATABASE syseng_academy OWNER syseng;
   CREATE DATABASE syseng_academy_test OWNER syseng;
   ```

2. **Configurar e iniciar el backend**:
   ```bash
   cd backend
   cp .env.example .env
   composer install
   php artisan key:generate
   php artisan migrate --seed
   php artisan serve --host=127.0.0.1 --port=8000
   ```

3. **Configurar e iniciar el frontend (proxy `/api` hacia `127.0.0.1:8000`)**:
   ```bash
   cd frontend
   bun install --frozen-lockfile
   bun run start
   ```
   `angular.json` utiliza `frontend/proxy.conf.json` para redirigir `/api/*` al backend local manteniendo cookies `HttpOnly` same-origin en `http://localhost:4200`.

### Producción (Docker)

La imagen raíz y `backend/Dockerfile` instalan dependencias PHP 8.4 (incluyendo `pdo_pgsql`, `phpredis`, Nginx y Supervisord). Las migraciones se ejecutan fuera del arranque web vía `preDeployCommand: php artisan migrate --force` en `render.yaml` (`RUN_MIGRATIONS_ON_BOOT=false` por defecto).

---

## 7. Contratos y endpoints principales

### Salud y plataforma
- `GET /api/ping` -> `200 text/plain` (`pong`). Liveness sin I/O externo.
- `GET /api/health` -> `200` (o `503` si falla PostgreSQL o Redis cuando `CACHE_STORE=redis`):
  ```json
  {
    "status": "ok",
    "service": "SysEng Academy API",
    "database": "connected",
    "cache": "file",
    "timestamp": 1765000000
  }
  ```

### Autenticación, sesión por cookies `HttpOnly` y OAuth PKCE
- `POST /api/auth/login`: establece cookies `HttpOnly` (`syseng_token` y `syseng_refresh`) y devuelve únicamente los datos públicos del usuario (sin exponer JWT en el cuerpo JSON).
- `POST /api/auth/refresh`: rota `syseng_refresh` (single-use) y renueva ambas cookies.
- `POST /api/auth/logout`: revoca globalmente tokens del usuario y expira las cookies de sesión.
- `GET /api/auth/me`: devuelve el usuario autenticado (sesión por cookie o header `Authorization: Bearer`).
- `GET /api/auth/{provider}/redirect` -> `GET/POST /api/auth/{provider}/callback` -> `POST /api/auth/{provider}/exchange`: flujo OAuth2 PKCE S256 con `state` firmado HMAC-SHA256 y cookie `syseng_oauth_bind`.

### Catálogo y ejecución de código (requiere autenticación en ejecución)
- `GET /api/courses`, `GET /api/learning-paths`, `GET /api/lessons/{slug}`, `GET /api/leaderboard`
- `GET /api/languages`: lista los lenguajes disponibles contrastados con el sandbox externo más `pseint` en cliente.
- `POST /api/code/execute` (protegido por `auth:jwt,sanctum`, cuota diaria y límite de `20` casos de prueba):
  - Entrada: `{ "language": "python", "code": "print(input())", "testCases": [{ "input": "hola", "expected": "hola" }] }`
  - Respuestas: `200` con `results`, `503` si el sandbox externo no está disponible, `422` si el lenguaje no está soportado (`bash` bloqueado en servidor) y `429` si se supera la cuota diaria.
- `GET /api/codelab/stream`: canal SSE autenticado con reconexión (`retry: 15000`) y envío `withCredentials: true`.

---

## 8. Scripts disponibles y suite de pruebas

| Ubicación | Comando | Propósito |
| --- | --- | --- |
| `backend/` | `php artisan test` | Suite PHPUnit (usa `backend/phpunit.xml` con PostgreSQL aislado `syseng_academy_test`) |
| `backend/` | `find app database routes config tests -name "*.php" -print0 \| xargs -0 -n1 php -l` | Verificación de sintaxis PHP |
| `frontend/` | `bun test src` | Suite de pruebas unitarias del frontend |
| `frontend/` | `bun run build` | Compilación de producción Angular |
| `frontend/` | `bun run start` | Servidor de desarrollo con `proxy.conf.json` |

`DatabaseSafetyGuard` impide ejecutar pruebas o comandos destructivos (`migrate:fresh`, `db:wipe`, `db:seed`, `test`) si `APP_ENV` es `local`/`testing` y `DB_HOST` o `DATABASE_URL` apuntan a un host remoto (como Neon).

---

## 9. Despliegue y CI/CD

- **Vercel (`vercel.json`, `frontend/vercel.json`)**: compila con `bun install --frozen-lockfile && bun run build`, publica `frontend/dist/frontend/browser`, aplica CSP estricto sin `unsafe-inline` en scripts y reescribe `/api/*` hacia el servicio Render.
- **Render (`render.yaml`)**: servicio Docker con `plan: starter`, `preDeployCommand: php artisan migrate --force`, `healthCheckPath: /api/health`, `ENABLE_WORKERS=true`, `LOG_CHANNEL=stderr` y `LOG_LEVEL=warning`.
- **GitHub Actions (`.github/workflows/ci.yml`)**: ejecuta en cada push/PR las pruebas y build de frontend con Bun, lint PHP + migraciones/seed + `php artisan test` contra PostgreSQL 16 efímero, construcción Docker + smoke test `/api/ping` y escaneo de secretos.

---

## 10. Licencia y autoría

Distribuido bajo licencia MIT. Ver [LICENSE](LICENSE).

Copyright (c) 2026 anthra123x
