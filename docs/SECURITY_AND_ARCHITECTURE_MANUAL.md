# Manual de Arquitectura y Seguridad — SysEng Academy

**Estado**: Vigente (actualizado en rama `fix/architecture-security-hardening`)  
**Alcance**: Frontend Angular 22, Proxy Vercel, Backend Laravel 13 en Render (Docker), PostgreSQL (Neon / local), Redis, Sandbox externo y CI/CD.

---

## 1. Topología real de producción y flujo de datos

```mermaid
flowchart LR
    U[Navegador / SPA Angular 22] -->|HTTPS same-origin /| V[Vercel CDN + Headers CSP]
    U -->|HTTPS same-origin /api/*| VR[Vercel Rewrite /api/* -> Render]
    VR -->|HTTPS TLS| N[Render Nginx + PHP-FPM 8.4 + Supervisord]
    N -->|PDO + SSL require| DB[(Neon PostgreSQL)]
    N -->|phpredis CACHE_STORE=redis| R[(Redis)]
    N -->|HTTPS POST/GET| SB[Sandbox Externo Piston / Judge0]
    N -->|HTTPS API key servidor| OR[OpenRouter AI API]
    N -->|HTTPS Resend API| RS[Resend Transactional Mail]
    N -->|OAuth2 Server-to-Server PKCE| OA[Google / GitHub OAuth]
```

- **Frontend (`frontend/`)**: Single Page Application en Angular 22 servida desde Vercel (`https://www.sysengacademy.site`). Los scripts externos en `frontend/public/analytics-init.js` y `frontend/public/sw-register.js` reemplazan a cualquier script inline para permitir un `Content-Security-Policy` estricto.
- **Mismo origen vía Vercel Rewrite (`vercel.json`)**: Todas las llamadas del navegador hacia `/api/*` se reescriben hacia el backend en Render. Esto elimina problemas de cookies cross-site, simplifica CORS y habilita cookies `HttpOnly` + `SameSite=Lax`.
- **Backend (`backend/`)**: Monolito modular Laravel 13 ejecutado dentro de Docker (`Nginx` + `PHP-FPM 8.4` + `Supervisord` para queue worker y scheduler) en Render (`plan: starter`).
- **Base de datos y caché**: PostgreSQL gestionado en Neon en producción (`DB_SSLMODE=require`), con PostgreSQL 16 local/CI aislado para desarrollo y pruebas. Redis (`REDIS_URL`) para caché/rate limiting/locks cuando está configurado.

---

## 2. Autenticación, sesiones `HttpOnly` y protección CSRF

1. **Almacenamiento seguro en navegador**:
   - Los endpoints `/api/auth/login`, `/api/auth/confirm-registration`, `/api/auth/refresh`, `/api/auth/change-password` y `/api/auth/social/exchange` emiten dos cookies `HttpOnly` (`Secure` en producción, `SameSite=Lax`):
     - `syseng_token`: JWT HS256 de vida corta (`JWT_TTL=60` minutos) con claims `iss`, `aud`, `typ`, `iat`, `exp`, `sub`, `jti`.
     - `syseng_refresh`: token opaco de un solo uso (`JWT_REFRESH_TTL=10080` minutos) almacenado como hash en caché y rotado en cada `/api/auth/refresh`.
   - Ningún JWT ni refresh token se expone en `localStorage`, ni en URL (`?token=`), ni en el cuerpo JSON de respuestas de sesión.
   - `Authorization: Bearer <jwt>` se mantiene únicamente para compatibilidad con clientes API automatizados y pruebas.
2. **Revocación global por usuario**:
   - `AuthTokenService::revokeAllForUser()` registra marca de tiempo con precisión de milisegundos; `JwtGuard` invalida automáticamente tokens emitidos antes de dicha marca (aplicado en `logout`, `changePassword` y `resetPassword`).
3. **Protección CSRF basada en origen (`EnforceCookieCsrfOrigin`)**:
   - Todo método mutante (`POST`, `PUT`, `PATCH`, `DELETE`) autenticado mediante cookie `syseng_token` valida `Origin` (o `Referer` si `Origin` está ausente) contra la lista blanca configurada en `CORS_ALLOWED_ORIGINS` / `FRONTEND_URL`. Peticiones con origen no autorizado reciben HTTP `403`.
4. **Inicialización y renovación en Angular**:
   - `app.config.ts` ejecuta `AuthService.initializeSession()` vía `provideAppInitializer`.
   - `authInterceptor` envía `withCredentials: true` (sin headers `Authorization` ni `X-User-Email` desde el navegador) y coordina una única llamada compartida a `/api/auth/refresh` ante respuestas `401`.
   - Las conexiones SSE (`codelab.service.ts`) y streaming AI (`ai-chat.service.ts`) requieren sesión activa y envían credenciales same-origin (`withCredentials: true` / `credentials: 'include'`).

---

## 3. Flujo OAuth2 endurecido (Google y GitHub)

El frontend inicia el login social exclusivamente llamando a `/api/auth/{provider}/redirect` (nunca expone secretos ni construye `state` manualmente):

1. `SocialAuthService` genera:
   - `nonce` aleatorio de un solo uso almacenado en caché.
   - Par PKCE `code_verifier` / `code_challenge` (`S256`).
   - `state` firmado con HMAC-SHA256 y enlace a cookie `HttpOnly` de navegador (`syseng_oauth_bind`).
2. Al regresar al backend (`/api/auth/{provider}/callback`), `SocialAuthController`:
   - Verifica firma HMAC del `state`, caducidad, consumo único del `nonce` en caché y coincidencia con `syseng_oauth_bind`.
   - Exige correo electrónico verificado por el proveedor antes de vincular automáticamente cuentas existentes y bloquea conflictos de propiedad entre cuentas sociales y usuarios locales.
3. Redirección limpia al SPA:
   - El callback no coloca tokens en la URL; emite únicamente un código efímero de un solo uso (`?oauth_code=...`) hacia el frontend.
   - El popup/vista de callback intercambia el código en `POST /api/auth/social/exchange`, que establece las cookies `HttpOnly` y notifica a la ventana principal mediante `window.postMessage(..., window.location.origin)` verificando `event.origin === window.location.origin` (sin comodín `'*'`).

---

## 4. Ejecución segura de código (Sandbox externo)

Se eliminó por completo la ejecución local de procesos (`proc_open`, filtros regex por palabras clave y rutas locales de sistema) dentro del contenedor API:

1. **`POST /api/code/execute` requiere autenticación (`auth:jwt,sanctum`)** y valida un máximo de `20` casos de prueba por solicitud (`SANDBOX_MAX_TEST_CASES`) más un presupuesto máximo de tiempo por petición.
2. **Delegación a motor externo (`SandboxExecutorService`)**:
   - Soporta Piston v2 (`/execute`, `/runtimes`) y Judge0 (`/submissions`, `/languages`) mediante `SANDBOX_ENGINE_PROVIDER`, `SANDBOX_ENGINE_URL` y `SANDBOX_API_KEY`.
   - Aplica cuota diaria por usuario autenticada y devuelve HTTP `429` al superarla o HTTP `503` si el sandbox externo no está configurado o es inalcanzable.
   - `GET /api/languages` consulta dinámicamente los runtimes reales del sandbox externo y mantiene `pseint` como soporte interpretado en cliente.
   - `bash` quedó excluido de `LanguageRegistry` y de ejecución en servidor (el simulador Git/CLI de lecciones se ejecuta localmente en navegador sin tocar el servidor).

---

## 5. Seguridad de plataforma, headers y observabilidad

- **CSP sin `unsafe-inline` en scripts (`vercel.json`, `frontend/vercel.json`, `backend/docker/nginx.conf`)**: restringe `script-src` a `'self'`, bloquea `object-src 'none'`, `frame-ancestors 'none'` y exige `Referrer-Policy: strict-origin-when-cross-origin` y `Permissions-Policy`.
- **CORS explícito (`backend/config/cors.php`)**: `supports_credentials: true` con orígenes estrictamente listados en `CORS_ALLOWED_ORIGINS` (producción: `https://www.sysengacademy.site` y `https://sysengacademy.site`; `localhost` permitido únicamente en entornos no productivos).
- **Proxies de confianza (`backend/bootstrap/app.php`)**: reemplazado el comodín `*` por rangos RFC1918 o lista explícita vía `TRUSTED_PROXIES`.
- **Rate Limiting (`AppServiceProvider`)**:
  - `auth-login`: límite por correo + IP para mitigar fuerza bruta en autenticación.
  - `api-user`: límite por ID de usuario autenticado (o IP para rutas anónimas).
- **Logging y errores**:
  - `LOG_CHANNEL=stderr` y `LOG_LEVEL=warning` en producción para evitar escritura sin límite en disco efímero y reducir ruido en logs.
  - Respuestas JSON uniformes en español para errores `403`, `404`, `405` y `429` sin filtrar trazas internas ni detalles sensibles.

---

## 6. Aislamiento de datos, pruebas y CI/CD

- **Guarda de seguridad de base de datos (`DatabaseSafetyGuard`)**:
  - Bloquea la ejecución de PHPUnit (`APP_ENV=testing`) y de comandos destructivos (`migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`, `db:seed`, `test`) si `DB_HOST` o `DATABASE_URL` apuntan a Neon o a un host no local en entornos `local`/`testing`.
- **Entornos locales separados**:
  - Desarrollo local: PostgreSQL `127.0.0.1:5432` base `syseng_academy`.
  - Testing local (`backend/phpunit.xml` con `force="true"`): base `syseng_academy_test`, transacciones `DatabaseTransactions` por prueba sin destruir datos de desarrollo.
- **CI en GitHub Actions (`.github/workflows/ci.yml`)**:
  - Frontend: `bun install --frozen-lockfile`, `bun test src`, `bun run build` y escaneo del bundle contra patrones de secretos.
  - Backend: lint PHP (`php -l`), servicio PostgreSQL 16 efímero, migraciones + seeders + `php artisan test`.
  - Docker + smoke test de `/api/ping` y escaneo estático global de secretos en el repositorio.

---

## 7. Operación, migraciones y backups en Neon

- **Despliegue en Render (`render.yaml`)**:
  - `plan: starter` (instancia persistente sin cold-starts ni pérdida de estado en caché local).
  - `preDeployCommand: php artisan migrate --force` (la aplicación arranca con `RUN_MIGRATIONS_ON_BOOT=false` por defecto para evitar carreras multi-réplica).
  - `healthCheckPath: /api/health`: valida conectividad real con PostgreSQL (y con Redis si `CACHE_STORE=redis`), devolviendo HTTP `503` si alguna dependencia crítica falla. `/api/ping` queda como endpoint ligero de liveness.
  - `ENABLE_WORKERS=true`: `supervisord.conf` ejecuta el worker de colas (`run-worker.sh`) y el scheduler (`run-scheduler.sh`).
- **Procedimiento recomendado de respaldo y restauración en Neon**:
  1. Mantener habilitado *Point-in-Time Restore (PITR)* / historial de snapshots en el proyecto Neon.
  2. Antes de migraciones estructurales mayores, crear un *Neon branch* de respaldo o ejecutar un snapshot lógico:
     ```bash
     pg_dump "$NEON_DATABASE_URL" --format=custom --no-owner --no-acl -f "backup_$(date +%Y%m%d_%H%M%S).dump"
     ```
  3. Para restaurar en una rama de verificación previa antes de promover:
     ```bash
     pg_restore --dbname="$NEON_RECOVERY_BRANCH_URL" --clean --if-exists --no-owner --no-acl backup_YYYYMMDD_HHMMSS.dump
     ```

---

## 8. Procedimiento obligatorio de rotación de secretos

Ningún secreto real debe versionarse en el repositorio ni embeberse en código cliente. Si una credencial estuvo expuesta en historial de Git o código previo, rotar en el panel correspondiente antes de desplegar a producción:

1. **Resend (`RESEND_API_KEY`)**: revocar la clave anterior en Resend Dashboard -> API Keys, generar una nueva con permisos de envío sobre `sysengacademy.site` y cargarla en Render.
2. **OpenRouter (`AI_API_KEY`)**: revocar la clave anterior en OpenRouter -> Keys (anteriormente expuesta en código cliente), crear una nueva clave exclusivamente del lado servidor con límite de gasto mensual y actualizarla en Render.
3. **Contraseña administrativa (`SEED_ADMIN_PASSWORD` / usuario administrador en Neon)**: rotar inmediatamente la contraseña del usuario administrador existente en producción mediante flujo autenticado de cambio de contraseña o comando administrativo seguro y eliminar cualquier valor literal en `.env` compartidos.
4. **Llaves de aplicación (`APP_KEY`, `JWT_SECRET`)**: rotar en Render cuando se requiera invalidar todas las sesiones y cookies previas (`php artisan key:generate --show` y clave aleatoria de 64 bytes hex/base64 para `JWT_SECRET`).
5. **OAuth (`GITHUB_CLIENT_SECRET`, `GOOGLE_CLIENT_SECRET`)**: regenerar en GitHub Developer Settings y Google Cloud Console; verificar que los Redirect URIs apunten únicamente a `https://www.sysengacademy.site/api/auth/{provider}/callback`.
6. **Sandbox y Redis (`SANDBOX_API_KEY`, `REDIS_URL`)**: configurar credenciales dedicadas en Render según el proveedor desplegado.
