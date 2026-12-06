# Análisis de arquitectura y hallazgos — SysEng Academy

**Documento de traspaso para el agente de programación**

- **Fecha del análisis:** 2026-12-04 (UTC)
- **Alcance:** arquitectura local y producción, conectividad Vercel/Render/Neon, autenticación Google/GitHub, ejecución de código, datos, pruebas y operación.
- **Estado:** análisis solamente. No se modificó código, configuración ni infraestructura.
- **Regla editorial:** este documento no usa etiquetas de prioridad. Todos los puntos listados son problemas a resolver; el orden de ejecución debe decidirse por dependencias técnicas, no por “alta/media/baja”.

---

## 0. Instrucciones para el agente que implementa

Leer esta sección antes de tocar el repositorio.

### 0.1. Restricciones de seguridad

1. **No ejecutar pruebas destructivas contra la base actual.** `backend/.env` apunta al PostgreSQL de Neon de producción. `backend/phpunit.xml` hereda ese host y base, y varios tests usan `RefreshDatabase`.
2. **No ejecutar** `php artisan migrate`, `migrate:fresh`, `db:seed`, `db:wipe` ni `php artisan test` con la configuración actual hasta que exista una base de test separada.
3. **No imprimir, copiar ni commitear secretos.** Hay claves reales en el repositorio y en el bundle del frontend. El documento solo indica ubicaciones; no reproduce valores.
4. **No explotar** la ejecución de código de producción más allá de pruebas benignas. El endpoint público ya fue verificado con `echo`/`print`; no se debe usar para leer archivos, variables, base de datos ni redes.
5. **No cambiar variables de entorno de producción** sin confirmación del propietario.
6. **No commitear directamente a `main`.** Usar `feature/…`, `fix/…`, `refactor/…` y Conventional Commits, según las convenciones del repositorio.

### 0.2. Orden recomendado por dependencias

No es una prioridad, es una secuencia para evitar romper producción:

1. Aislar entornos y secretos (base de test, `.env`, rotación).
2. Corregir el flujo OAuth y la entrega del token.
3. Resolver disponibilidad del backend y timeouts.
4. Sacar la ejecución de código del contenedor de la API.
5. Endurecer sesión, CORS, rate limiting y observabilidad.
6. Añadir CI y pruebas de contrato.
7. Actualizar documentación.

### 0.3. Convenciones del proyecto

- Backend: Laravel modular (`app/Modules/...`), controladores delgados, servicios y DTOs existentes. Evitar lógica de negocio nueva en controladores.
- Frontend: Angular standalone, servicios en `frontend/src/app/core/services`, componentes en `features`.
- Pruebas backend: PHPUnit con el runner nativo; no introducir `sleep` ni red real.
- Pruebas frontend: `bun test`.
- No añadir dependencias sin justificación y sin actualizar el lockfile correcto.

---

## 1. Resumen ejecutivo

La arquitectura real es:

```
Navegador
  └── https://www.sysengacademy.site            (Vercel, Angular SPA)
        └── rewrite /api/(.*)
              └── https://sysengacademy.onrender.com   (Render Free, Docker)
                    ├── Nginx → PHP-FPM 8.4
                    ├── Laravel 13 (JWT + Sanctum fallback)
                    └── Neon PostgreSQL (pooler us-east-2)
```

La documentación del repositorio describe otra arquitectura: un backend serverless en `frontend/api/index.ts` con `@neondatabase/serverless`. Ese archivo no existe; el backend real es Laravel en Render.

Hallazgos principales:

- El arranque en frío de Render medido fue de **24,6 s**, mientras el frontend aborta GET a los **20 s** y POST a los **25 s**.
- El keep-alive de GitHub Actions está programado cada 10 minutos, pero en la práctica se ejecutó **2–5 veces al día**. Render Free duerme por inactividad, por lo que el backend pasa la mayor parte del tiempo en frío.
- El `state` OAuth se acepta en base64 sin firma y confía en un `user_id` enviado por el cliente. Esto permite vincular una cuenta social a un usuario arbitrario y emitir un JWT para ese usuario.
- La ejecución de código es pública y corre en el mismo contenedor que la API. El filtro de seguridad es una lista de expresiones regulares evadible. En producción solo funcionan PHP y Python; el resto de lenguajes anunciados falla con `exit_code: 127`.
- El `.env` local apunta a la base Neon de producción y la configuración de tests puede borrar y recrear el esquema de producción.
- Hay credenciales reales versionadas: contraseña del administrador sembrado, claves de Resend y una clave de OpenRouter embebida en el bundle del navegador.
- No hay CI. El único workflow es el keep-alive.

La hipótesis “Render daña Google Auth” es parcialmente correcta: **no falla por credenciales ni por redirect URI**; falla por latencia, cold start, timeouts y por un diseño OAuth inseguro que existe independientemente de Render.

---

## 2. Arquitectura real y configuración observada

### 2.1. Rutas y despliegue

- `vercel.json` y `frontend/vercel.json` reescriben `/api/(.*)` a `https://sysengacademy.onrender.com/api/$1`.
- `render.yaml` despliega un servicio Docker `syseng-backend`, plan `free`.
- `render.yaml` define `CACHE_STORE=database` y `QUEUE_CONNECTION=database`.
- `render.yaml` no define `APP_URL`, `APP_LOCALE`, `APP_FALLBACK_LOCALE`, `SESSION_DRIVER`, `LOG_LEVEL`, `LOG_CHANNEL` ni `MAIL_MAILER`.
- El backend se sirve con Nginx + PHP-FPM dentro de un único contenedor.
- `backend/docker/supervisord.conf` solo levanta `php-fpm` y `nginx`.
- `backend/docker/entrypoint.sh` ejecuta `migrate --force` en cada arranque.

### 2.2. Contradicciones con la documentación

- `docs/SECURITY_AND_ARCHITECTURE_MANUAL.md:48-51` afirma que el backend principal es un “Serverless API Gateway (`frontend/api/index.ts`)” con `@neondatabase/serverless`; ese archivo no existe y el backend real es Laravel.
- `README.md:20` dice “15 migraciones”; hay 34 en `backend/database/migrations`.
- `frontend/package.json` conserva `@neondatabase/serverless` y `bcryptjs` sin imports en `frontend/src`.
- `frontend/package.json` declara `packageManager: bun@1.4.2`, existe `package-lock.json`, y Vercel ejecuta `npm install`.

### 2.3. Dominios

- `https://sysengacademy.site/*` responde 308 hacia `https://www.sysengacademy.site/*`.
- `https://www.sysengacademy.site` sirve la SPA desde Vercel.
- `https://sysengacademy.onrender.com` es accesible directamente y responde la API.
- `https://api.sysengacademy.site` resuelve a Vercel pero devuelve 404; no tiene proyecto/rewrite configurado.

---

## 3. Pruebas ejecutadas y evidencia

### 3.1. Producción

| Prueba | Resultado observado |
|---|---|
| `GET /api/ping` en frío | 200, TTFB **24,646 s** |
| `GET /api/ping` en caliente | 200, 0,23–0,32 s |
| `GET /api/courses?per_page=3` | 200, 0,72 s |
| `GET /` | 200, Vercel cache HIT, 0,51 s |
| Preflight con `Origin: https://evil.example` | 204, `access-control-allow-origin: *` |
| `GET /api/auth/google/redirect?json=true` | 200, URL con `redirect_uri=https://www.sysengacademy.site/api/auth/google/callback` |
| `GET /api/auth/github/redirect?json=true` | 200, mismo patrón |
| `POST /api/auth/google/exchange` con código falso | 400 de Google `invalid_grant / Malformed auth code` → cliente, secret y redirect URI aceptados |
| `POST /api/auth/github/exchange` con código falso | 400 de GitHub `Bad credentials` → el secret está configurado y la petición llega a GitHub |
| `GET /api/auth/google/callback` con `state` base64 sin firmar | El estado fue aceptado; se intentó el intercambio y falló por el código falso |
| `POST /api/code/execute` PHP | 200, `stdout: 42` |
| `POST /api/code/execute` Python | 200, `PY_OK` |
| `POST /api/code/execute` JavaScript/TypeScript/C/C++/Java/Bash | HTTP 200 con `exit_code: 127`; faltan `node`, `gcc`, `g++`, `bash` |
| `GET /api/languages` | Anuncia PHP, Python, JS, TS, C, C++ y otros con `engine: piston` |
| `GET /api/codelab/stream` sin token | 401 |
| `GET /api/auth/me` con Bearer inválido vía Vercel | 401 `Unauthenticated.`; el proxy reenvía cabeceras |
| `POST /api/auth/login` con cuerpo vacío | Mensajes en español por validación personalizada |
| `GET /api/does-not-exist` | 404 en inglés |
| `GET /api/health` | 200, `status: ok`, `database: connected` |
| Workflow keep-alive | Programado `*/10`; runs observados ~2–5/día |
| `GET https://api.sysengacademy.site/api/ping` | 404 en Vercel |
| `GET https://sysengacademy.site/` | 308 a `https://www.sysengacademy.site/` |

### 3.2. Local

| Prueba | Resultado |
|---|---|
| `GET /api/health` | 200; 1,36 s la primera consulta y 0,74 s la siguiente (Neon remoto) |
| `GET /api/courses` | 200, 1,16 s |
| `GET /api/auth/google/redirect?json=true` | 200, genera URL |
| `POST /api/auth/google/exchange` con código falso | 400 “Falta configurar GOOGLE_CLIENT_SECRET” |
| `POST /api/auth/github/exchange` con código falso | 400 “Falta configurar GITHUB_CLIENT_SECRET” |
| `POST /api/code/execute` PHP/JS | 200, `42`; local sí tiene PHP y Node |
| `php artisan test --filter=JwtGuardTest` con `CACHE_STORE=array` | 4/4 tests, 10 aserciones |
| `bun test` | 59/59 tests, 130 aserciones |
| `bun run build` | Correcto |
| Suite Unit aislada con SQLite | No ejecutable: falta `pdo_sqlite` en el PHP local |
| Feature tests | No ejecutados a propósito por riesgo destructivo sobre Neon |

### 3.3. Comandos de reproducción seguros

```bash
# Producción: solo lecturas
curl -sS -o /dev/null -w "http=%{http_code} ttfb=%{time_starttransfer}s\n" \
  --max-time 60 https://www.sysengacademy.site/api/ping

# Local: solo GET y endpoints de lectura
php artisan serve --host=127.0.0.1 --port=8010
curl -sS http://127.0.0.1:8010/api/health

# Pruebas frontend
cd frontend && bun test && bun run build

# Test backend sin BD
cd backend && CACHE_STORE=array php artisan test --filter=JwtGuardTest
```

No ejecutar `php artisan test` completo, `migrate`, `db:seed` ni `migrate:fresh` con la configuración actual.

---

## 4. Hallazgos detallados

### A. Plataforma y conectividad

#### A1. El cold start supera los timeouts del cliente

- **Evidencia:** `frontend/src/app/core/services/api.service.ts:42-52` configura `timeout(20000)` para GET y `25000` para POST.
- **Medición:** `GET /api/ping` en frío tardó 24,646 s.
- **Consecuencia:** un GET en frío muere en el cliente antes de que Render responda. El callback OAuth es POST y queda al límite del timeout.
- **Dirección de solución:** eliminar el cold start (instancia always-on) o alinear timeouts, reintentos y UX con el tiempo real. Un timeout mayor no resuelve la causa; solo evita el aborto prematuro.

#### A2. El keep-alive no mantiene despierto Render

- **Evidencia:** `.github/workflows/keep-alive.yml:4-6` declara `cron: '*/10 * * * *'`.
- **Observación:** los runs reales fueron aproximadamente 2–5 por día; por ejemplo, 2026-12-03T12:56, 2026-12-02T10:40, 2026-12-01T11:56, 2026-11-30T23:17, 2026-11-30T09:57.
- **Consecuencia:** Render Free duerme tras ~15 minutos de inactividad. El backend pasa la mayor parte del día en frío.
- **Dirección de solución:** instancia always-on o cron externo fiable. GitHub Actions no es un scheduler de alta frecuencia confiable para repos con poca actividad.

#### A3. El health check no refleja una caída de base de datos

- **Evidencia:** `backend/routes/api.php:18-33`.
- **Comportamiento:** `status` siempre es `"ok"`; solo cambia `database` a `"error"`.
- **Consecuencia:** un monitor que valida el código HTTP 200 considera sano el servicio aunque Neon no responda. El workflow keep-alive usa `curl -f`, que también acepta ese 200.
- **Dirección de solución:** devolver 503 cuando la dependencia crítica falle, o separar liveness/readiness.

#### A4. El proxy Vercel→Render añade un salto y modos de fallo

- **Evidencia:** `vercel.json` y `frontend/vercel.json` reescriben `/api/(.*)` a Render.
- **Consecuencia:** en frío, Vercel puede devolver 502/504. El callback reintenta solo `502/504/status 0` (`frontend/src/app/features/auth/callback/oauth-callback.component.ts:380-385`), pero no cubre el timeout de Angular (`TimeoutError`, sin `status`). Un código OAuth es de un solo uso: si el primer intento llega tarde, el reintento recibe `invalid_grant`.
- **Dirección de solución:** API en dominio propio (`api.sysengacademy.site`) sin rewrite, o backend always-on y timeouts coordinados.

#### A5. Render Free es efímero y migra en cada arranque

- **Evidencia:** `backend/docker/entrypoint.sh:20-24`.
- **Comportamiento:** `php artisan migrate --force` en cada boot; si falla, solo imprime un aviso.
- **Consecuencia:** cada reinicio paga migraciones contra Neon frío; el esquema puede quedar desincronizado si la migración falla; no hay backup ni ventana de mantenimiento.
- **Dirección de solución:** release phase o pipeline de despliegue con migración controlada, backup previo y migraciones expand-and-contract.

#### A6. No hay worker de colas ni scheduler

- **Evidencia:** `backend/docker/supervisord.conf` solo define `php-fpm` y `nginx`; `render.yaml` configura `QUEUE_CONNECTION=database`; `backend/routes/console.php:36` define `codelab:generate-ai-challenges --count=2` con `dailyAt('00:05')`.
- **Consecuencia:** no se procesan jobs encolados y la generación diaria de retos nunca corre. La tabla `jobs` puede acumular registros si se añaden jobs en el futuro.
- **Dirección de solución:** añadir `schedule:work` y un worker de colas al supervisor, o usar cron/servicio externo; si no hay jobs, retirar `QUEUE_CONNECTION=database`.

#### A7. Cada request autenticado toca Neon

- **Evidencia:** `render.yaml` define `CACHE_STORE=database`; `JwtGuard` usa caché para el perfil, blacklist y rate limiting; `config/session.php:21` usa `database` por defecto y `render.yaml` no define `SESSION_DRIVER`.
- **Consecuencia:** el JWT evita consultar `users`, pero cada request consulta la tabla `cache` en Neon. Con Neon frío, la latencia de red se paga en cada operación. La SPA con JWT no necesita sesiones de BD.
- **Dirección de solución:** Redis para caché/rate limit/estados OAuth; definir `SESSION_DRIVER` explícito; evitar sesiones de BD si no se usan.

#### A8. El backend directo permite saltarse el rate limit

- **Evidencia:** `backend/bootstrap/app.php` usa `trustProxies(at: '*')`; el servicio `sysengacademy.onrender.com` es público; el rate limiter usa `$request->ip()`.
- **Consecuencia:** un atacante puede llamar directo a Render y falsificar `X-Forwarded-For` para evadir límites por IP.
- **Dirección de solución:** restringir el origen a Vercel/Cloudflare, exigir un secreto de proxy, o exponer la API solo detrás de un dominio controlado.

#### A9. `api.sysengacademy.site` está roto

- **Evidencia:** resuelve a Vercel y `GET /api/ping` devuelve 404.
- **Consecuencia:** dominio de API confuso y no funcional. Si se decide separar la API, hay que configurarlo correctamente.
- **Dirección de solución:** crear el proyecto/dominio, apuntarlo al backend o eliminarlo del DNS.

#### A10. Logs en disco efímero y nivel `debug`

- **Evidencia:** `render.yaml` no define `LOG_LEVEL`; `backend/config/logging.php:64` usa `env('LOG_LEVEL', 'debug')`; el canal `single` escribe en `storage/logs`.
- **Consecuencia:** los logs se pierden en cada reinicio y el nivel `debug` genera volumen y posibles datos personales.
- **Dirección de solución:** `LOG_LEVEL=warning` o `error`, salida a stdout o drain externo, y error tracking.

#### A11. Render Free no tiene persistencia

- **Evidencia:** `render.yaml` no define disco persistente; `FILESYSTEM_DISK` usa `local` por defecto.
- **Consecuencia:** cualquier archivo futuro (avatares, exports, certificados) se pierde al reiniciar. Hoy no se encontraron uploads, pero la arquitectura no lo soporta.
- **Dirección de solución:** decidir si se necesita almacenamiento de objetos (S3/R2) antes de añadir funcionalidades de archivos.

---

### B. Autenticación y OAuth

#### B1. `state` OAuth no firmado y `user_id` confiado del cliente

- **Evidencia:** `backend/app/Modules/Auth/Services/SocialAuthService.php:60-79` decodifica el `state` en base64 si no está en caché; acepta `provider`, `user_id`, `scope_type` y `redirect_uri`.
- **Evidencia:** `SocialAuthService.php:146-171` hace `User::find($linkingUserId)` y vincula la cuenta social a ese usuario si no existe una identidad social previa.
- **Prueba:** un `state` con `{"provider":"google","user_id":1}` fue aceptado por el callback de producción; el flujo solo falló después por el código falso.
- **Consecuencia:** un atacante puede iniciar OAuth con su propia cuenta, fabricar un `state` con el `user_id` de la víctima y recibir un JWT de la víctima. Es toma de cuenta por ID de usuario, sin necesitar correo ni contraseña.
- **Dirección de solución:** eliminar el fallback base64; firmar el `state` con HMAC, caducidad y nonce; vincularlo a una sesión/cookie del navegador; no aceptar `user_id` del cliente; exigir consentimiento explícito para vincular cuentas.

#### B2. El frontend ignora el flujo OAuth del backend

- **Evidencia:** `frontend/src/app/core/services/auth.service.ts:278-317` construye el `state` en el navegador y abre directamente Google/GitHub con client IDs hardcodeados.
- **Consecuencia:** el backend tiene `/auth/{provider}/redirect`, pero el flujo real no lo usa. El `state` no está atado a sesión, cookie, nonce del servidor ni PKCE. La protección CSRF es efectivamente inexistente.
- **Dirección de solución:** un único flujo: el frontend solicita la URL al backend o usa PKCE; el backend emite y valida el `state`; el frontend no construye parámetros OAuth.

#### B3. Entrega del token por URL y por `postMessage` sin origen

- **Evidencia:** en móvil, `auth.service.ts:323-326` navega en la misma pestaña; `SocialAuthController.php:86` redirige a `https://www.sysengacademy.site/?token=...`; `frontend/src/app/app.ts:72-81` lee el token de la URL.
- **Evidencia:** `oauth-callback.component.ts:411` y `:434` usan `postMessage(..., '*')`.
- **Evidencia:** `auth.service.ts:343-357` escucha mensajes sin validar `event.origin`.
- **Consecuencia:** el JWT queda en la URL, historial y logs de Vercel hasta que `replaceState` lo limpia. El listener acepta mensajes de cualquier origen, habilitando login CSRF con un token ajeno.
- **Dirección de solución:** cookie `HttpOnly`/`Secure`/`SameSite` o canal verificado; validar `event.origin`; eliminar `'*'`; no poner tokens en query string.

#### B4. Credenciales OAuth: producción correcta, local incompleta

- **Evidencia:** producción tiene `GOOGLE_CLIENT_SECRET` y `GITHUB_CLIENT_SECRET`; el exchange llega a los proveedores.
- **Evidencia:** `backend/.env` local no define `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GITHUB_CLIENT_ID` ni `GITHUB_CLIENT_SECRET`.
- **Consecuencia:** el login social no se puede probar en local. Los client IDs están hardcodeados en el frontend y duplicados en `render.yaml`.
- **Dirección de solución:** variables por entorno, sin hardcodear IDs en el frontend; documentar los callbacks por entorno.

#### B5. JWT en `localStorage`, sin CSP y con CORS abierto

- **Evidencia:** `auth.service.ts:213-216` guarda token y usuario en `localStorage`.
- **Evidencia:** `backend/config/cors.php:23-27` permite `allowed_origins => ['*']`.
- **Evidencia:** no hay cabecera CSP en `vercel.json` ni en `backend/docker/nginx.conf`.
- **Consecuencia:** cualquier XSS puede leer el JWT; cualquier origen puede llamar a la API. El interceptor además envía `X-User-Email`, que hoy el backend ignora pero es una superficie futura.
- **Dirección de solución:** CSP estricta, CORS con allowlist, revisar almacenamiento del token, eliminar cabeceras muertas.

#### B6. El endpoint `exchange` filtra errores internos

- **Evidencia:** `backend/app/Http/Controllers/Api/SocialAuthController.php:52-70` devuelve `$e->getMessage()`.
- **Observación:** en producción se vio el cuerpo completo de la respuesta de Google/GitHub, URLs y mensajes internos.
- **Consecuencia:** divulgación de detalles de integración; no expone el secret, pero facilita diagnóstico a un atacante.
- **Dirección de solución:** mapear errores a mensajes públicos y registrar el detalle solo en logs internos.

#### B7. `/auth/{provider}/redirect` no tiene rate limit

- **Evidencia:** `backend/routes/api.php:54-56`.
- **Consecuencia:** cada llamada escribe `oauth_state_*` en la caché de Neon. Un flood llena la tabla `cache` y consume conexiones.
- **Dirección de solución:** `throttle` por IP y por sesión; TTL corto; limpieza de estados.

#### B8. JWT de 7 días sin refresh ni validación de `iss`

- **Evidencia:** `backend/config/auth.php:35` fija `JWT_TTL=10080`; `backend/app/Auth/JwtGuard.php:107-116` valida `sub`, `exp` y blacklist, pero no `iss` ni `aud`.
- **Consecuencia:** un token robado es válido una semana; no hay rotación ni revocación global; la blacklist depende de la caché de BD.
- **Dirección de solución:** TTL corto + refresh, validación de `iss`/`aud`, revocación global y almacenamiento seguro.

---

### C. Ejecución de código y CodeLab

#### C1. Ejecución de código arbitrario pública

- **Evidencia:** `backend/routes/api.php:82` expone `POST /api/code/execute` fuera del grupo autenticado.
- **Evidencia:** `backend/app/Http/Controllers/Api/CodeExecutionController.php:112-127` ejecuta `php`, `python3`, `node`, `gcc`, `bash`, etc. con `proc_open`.
- **Evidencia:** `CodeExecutionController.php:387-423` usa regex como único filtro.
- **Prueba:** PHP y Python devolvieron salida correcta sin token en producción.
- **Consecuencia:** cualquier persona puede ejecutar código en el contenedor de la API. El filtro no bloquea lectura de archivos, `include`, `glob`, `ReflectionFunction` ni construcciones dinámicas. `config:cache` deja `bootstrap/cache/config.php` con secretos legible por el proceso.
- **Dirección de solución:** sacar la ejecución a un runner aislado (Piston, Judge0, contenedor efímero) con usuario sin privilegios, seccomp, límites de CPU/memoria/tiempo y red bloqueada; autenticar y cuotar.

#### C2. La API anuncia lenguajes que el runtime no soporta

- **Evidencia:** `GET /api/languages` devuelve PHP, Python, JS, TS, C, C++ y otros con `engine: "piston"`.
- **Evidencia:** `CodeExecutionController.php:16-22` define `PISTON_API_URL`, pero no se usa; `runLocally` siempre ejecuta localmente.
- **Prueba:** en producción solo PHP y Python responden; JS/TS/C/C++/Java/Bash devuelven `exit_code: 127`.
- **Consecuencia:** el contrato público es falso y la experiencia de CodeLab se rompe para los lenguajes más usados.
- **Dirección de solución:** implementar Piston de verdad o limitar `/api/languages` a los runtimes reales; añadir pruebas de contrato.

#### C3. `PATH` hardcodeado a rutas del desarrollador

- **Evidencia:** `CodeExecutionController.php:150-153` usa `/home/omicron/.bun/bin:/home/omicron/.local/bin:/usr/local/sbin:/usr/local/bin:/usr/bin`.
- **Consecuencia:** en Alpine se excluye `/bin`, por eso `cat` no existe para el proceso; `/home/omicron` no existe en el contenedor. El comportamiento local y el de producción divergen.
- **Dirección de solución:** construir el `PATH` desde el entorno del contenedor; añadir un runtime explícito por lenguaje.

#### C4. Sin cuotas efectivas ni límite de casos de prueba

- **Evidencia:** `CodeExecutionController.php:47-55` valida `tests` como array sin máximo de elementos; cada caso lanza un proceso con timeout de 5 s.
- **Consecuencia:** un request puede lanzar muchos procesos; el rate limit es por IP y evadible por el proxy.
- **Dirección de solución:** límite de casos, presupuesto total por request, cuota por usuario, cola y límites de recursos.

#### C5. El SSE de CodeLab no puede autenticarse

- **Evidencia:** `frontend/src/app/features/codelab/codelab.service.ts:495-510` usa `new EventSource('/api/codelab/stream')`.
- **Evidencia:** `backend/routes/api.php:96` protege la ruta con `auth:jwt,sanctum`; `EventSource` no permite enviar `Authorization`.
- **Prueba:** `GET /api/codelab/stream` sin token devuelve 401.
- **Consecuencia:** el “tiempo real” por SSE nunca funciona en el navegador; solo queda el polling cada 10 s. El stream además emite un evento y termina (`CodelabController.php:422-435`).
- **Dirección de solución:** `fetch` con `Authorization` y lectura de stream, cookie de sesión, o token de corta vida para SSE; implementar un stream real o eliminar el SSE.

#### C6. Código muerto de Piston

- **Evidencia:** `PISTON_API_URL`, `handlePistonError` y los metadatos `piston_runtime`/`piston_version` no se usan.
- **Consecuencia:** confusión sobre el motor real y deuda de mantenimiento.
- **Dirección de solución:** eliminar o completar la integración.

---

### D. Datos, desarrollo y pruebas

#### D1. El `.env` local apunta a Neon de producción

- **Evidencia:** `backend/.env` define el host del pooler de Neon y `DB_DATABASE=neondb`.
- **Consecuencia:** cualquier `migrate`, `migrate:fresh`, `db:seed` o test de feature ejecutado en local opera sobre producción.
- **Dirección de solución:** bases separadas por entorno (Neon branch o PostgreSQL local), `.env.example` sin valores reales y un guard que rechace producción en local.

#### D2. La configuración de tests es destructiva

- **Evidencia:** `backend/phpunit.xml:26` fija `DB_CONNECTION=pgsql` pero no `DB_HOST` ni `DB_DATABASE`; hereda el `.env` de producción.
- **Evidencia:** `backend/tests/Feature/AuthWorkflowTest.php:6`, `CourseReviewTest.php:7` y `NotificationTest.php:7` usan `RefreshDatabase`.
- **Consecuencia:** ejecutar la suite puede borrar y recrear el esquema de Neon.
- **Dirección de solución:** `DB_HOST`/`DB_DATABASE` de test explícitos, base efímera, y bloquear la suite si el host es producción.

#### D3. Credenciales reales en el repositorio

- **Evidencia:** `backend/database/seeders/UserSeeder.php:14-18` crea el administrador principal con una contraseña literal.
- **Evidencia:** la misma contraseña aparece en `backend/app/Modules/Performance/Services/LoadSimulationService.php:76-82` y `backend/tests/Feature/ModularMonolithArchitectureTest.php:31-35`.
- **Consecuencia:** la contraseña del administrador de producción está versionada. No se reproduce el valor en este documento.
- **Dirección de solución:** rotar la contraseña, eliminar credenciales de seeders/tests, usar factories y variables de entorno; revisar el historial de Git.

#### D4. Claves de terceros embebidas

- **Evidencia:** `backend/config/services.php:22` y `backend/app/Services/TransactionalMailService.php:23,31` contienen claves de Resend en base64 y lógica de “clave activa de respaldo”.
- **Evidencia:** `frontend/src/app/features/ai-companion/ai-companion.component.ts:460` contiene una clave de OpenRouter embebida en el bundle; coincide con `AI_API_KEY` del `.env` local (verificado por longitud y comparación, sin imprimir el valor).
- **Consecuencia:** cualquier usuario puede extraer la clave de OpenRouter y consumir crédito; las claves de Resend permiten enviar correo con el dominio si no se rotan.
- **Dirección de solución:** rotar ambas claves, eliminar fallbacks, mover las llamadas de IA al backend y usar un gestor de secretos.

#### D5. No hay CI

- **Evidencia:** `.github/workflows` solo contiene `keep-alive.yml`.
- **Consecuencia:** no se ejecutan build, lint, tests ni migraciones en un entorno efímero; los errores llegan a producción.
- **Dirección de solución:** workflow de CI con Angular build/test, Laravel test contra PostgreSQL efímero, build de Docker y smoke tests.

#### D6. No se puede aislar la suite localmente

- **Evidencia:** el PHP local no tiene `pdo_sqlite`; `php -m` solo muestra `pdo_pgsql`. No hay Docker disponible.
- **Consecuencia:** no hay una forma segura y rápida de ejecutar la suite completa en local.
- **Dirección de solución:** instalar `pdo_sqlite`/PostgreSQL local o usar un contenedor de test; documentar el procedimiento.

#### D7. Lockfiles y build inconsistentes

- **Evidencia:** `frontend/package.json` declara `packageManager: bun@1.4.2`; existe `package-lock.json`; `vercel.json` ejecuta `npm install`.
- **Consecuencia:** builds no reproducibles y posible deriva de dependencias.
- **Dirección de solución:** un solo gestor, lockfile versionado y build reproducible.

#### D8. Migraciones y documentación desalineadas

- **Evidencia:** hay 34 migraciones; `README.md:20` dice 15.
- **Consecuencia:** expectativas incorrectas sobre el esquema y el tiempo de despliegue.
- **Dirección de solución:** actualizar documentación y añadir un chequeo de conteo/estado en CI.

---

### E. Frontend y contratos

#### E1. Timeouts incompatibles con el cold start

- Ya descrito en A1. El “warmup” (`auth.service.ts:257-265`) dispara `fetch /health` en cada carga; ayuda a despertar, pero no garantiza que el callback encuentre la instancia caliente y añade una consulta a Neon.

#### E2. El override de API en `localStorage` permite redirigir tráfico con JWT

- **Evidencia:** `frontend/src/app/core/services/api.service.ts:10-19` acepta `localStorage.syseng_api_url` o `window.__API_URL__`.
- **Consecuencia:** si un XSS o una extensión lo cambia, el interceptor adjunta el Bearer a un dominio externo.
- **Dirección de solución:** eliminar el override en producción o restringirlo a un allowlist de desarrollo.

#### E3. Idioma inconsistente en producción

- **Evidencia:** `render.yaml` no define `APP_LOCALE`; `backend/config/app.php:81` usa `en` por defecto; `.env.example` define `es`.
- **Observación:** los 404 de producción salen en inglés y las validaciones personalizadas en español.
- **Dirección de solución:** `APP_LOCALE=es`, `APP_FALLBACK_LOCALE=es`, revisar todos los mensajes.

#### E4. Ruta de callback Angular duplicada

- **Evidencia:** `loginWithSocial` usa `/api/auth/{provider}/callback`; `frontend/src/app/features/auth/callback/oauth-callback.component.ts` implementa otro callback en `/auth/callback`.
- **Consecuencia:** dos flujos OAuth conviven; el componente alterno usa `postMessage('*')` y no participa del flujo principal.
- **Dirección de solución:** unificar en un solo flujo y eliminar el código muerto.

---

### F. Operación y correo

#### F1. El fallback de correo puede terminar en `log`

- **Evidencia:** `render.yaml` no define `MAIL_MAILER`; `backend/config/mail.php:17` usa `log` por defecto.
- **Consecuencia:** el camino principal es Resend por HTTP, pero si falla, el fallback de Laravel no envía correo real. No hay monitoreo de entregabilidad.
- **Dirección de solución:** definir `MAIL_MAILER`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`; monitorizar rebotes y fallos de Resend.

#### F2. No hay retención ni backup visibles

- **Evidencia:** Neon es la única copia; `migrate --force` en cada boot; no hay política de restauración documentada.
- **Consecuencia:** un error de migración o un borrado accidental no tiene procedimiento de recuperación.
- **Dirección de solución:** backups automáticos, prueba de restauración y ventana de mantenimiento.

---

## 5. Hipótesis Render / Google Auth

**No falla por configuración OAuth.** Las pruebas de `exchange` demuestran que Google acepta `client_id`, `client_secret` y `redirect_uri`; el error es `invalid_grant` por el código falso. GitHub también tiene su secret y llega a su API. El backend puede hablar con ambos proveedores.

**Sí falla por disponibilidad y por el diseño del flujo:**

1. Render Free duerme y el keep-alive real corre pocas veces al día. El callback cae en frío y tarda ~25 s.
2. El cliente aborta a los 20/25 s y el reintento no cubre el timeout del cliente. El código OAuth es de un solo uso; el reintento puede fallar con `invalid_grant`.
3. El salto Vercel→Render añade 502/504 y un punto más de fallo.
4. El `state` no está atado al backend; el flujo no puede reanudarse de forma segura y el fallback base64 se acepta siempre.
5. `migrate --force` en cada arranque puede alargar o tumbar el callback si coincide con un reinicio o una migración.

La solución no es “quitar Google de Render”, sino separar disponibilidad de autenticación: backend always-on (o cold start gestionado), callback idempotente, timeouts coherentes y `state` firmado y vinculado a la sesión.

---

## 6. Frentes de trabajo

Todos los frentes son problemas abiertos. No hay etiquetas de prioridad.

### Frente 1. Topología y disponibilidad

- Decidir el destino del backend: Render de pago always-on, Railway/Fly/VPS, o scale-to-zero con otro diseño.
- Eliminar el rewrite `/api/*` de Vercel o mover la API a `https://api.sysengacademy.site` con dominio propio y llamadas directas.
- Sustituir el keep-alive por un mecanismo real y definir health checks que incluyan la BD.
- Configurar `healthCheckPath`, reinicios controlados y ventanas de despliegue.

**Criterio de aceptación:** una solicitud a `/api/ping` y a `/api/courses` responde en menos de 2 s en el percentil alto, sin cold starts visibles para el usuario, y un monitor detecta una caída de Neon.

### Frente 2. Autenticación OAuth

- Eliminar el fallback base64 no firmado y el `user_id` confiado del cliente.
- Firmar el `state` con HMAC, caducidad, nonce y vínculo a la sesión/navegador; usar PKCE.
- Mover el intercambio de código completamente al backend; el frontend no construye el `state` ni abre el proveedor con parámetros propios.
- Entregar el JWT por cookie `HttpOnly`/`Secure`/`SameSite` o por un canal verificado, nunca por query string.
- Validar `event.origin` en todos los `postMessage`; eliminar `'*'`.
- Definir consentimiento explícito para vincular cuentas y auditar el auto-link por correo.

**Criterio de aceptación:** un `state` fabricado o reutilizado es rechazado; un `state` de otro navegador no completa el flujo; no hay tokens en URLs ni en `postMessage` sin origen validado.

### Frente 3. Secretos y credenciales

- Rotar las claves de Resend y OpenRouter expuestas y purgar el historial si corresponde.
- Eliminar claves embebidas y fallbacks en `services.php`, `TransactionalMailService.php` y el componente de IA.
- Mover las llamadas a OpenRouter al backend; el navegador no debe portar la clave.
- Rotar la contraseña del administrador sembrado y eliminar credenciales de seeders, tests y simulación de carga.
- Añadir escaneo de secretos en CI.

**Criterio de aceptación:** `git grep` no encuentra claves ni contraseñas; el bundle del frontend no contiene claves de terceros; las claves antiguas están revocadas.

### Frente 4. Sesión y autorización

- Sacar el JWT de `localStorage`; si se mantiene, añadir CSP estricta y sanear todos los puntos de XSS.
- Revisar TTL, refresh, revocación global y validación de `iss`/`aud`.
- Restringir CORS a orígenes explícitos; eliminar `*`.
- Añadir rate limit por cuenta además de por IP y proteger el backend directo con allowlist/WAF o secreto de proxy.
- Corregir el rate limit de `/auth/{provider}/redirect`.

**Criterio de aceptación:** un origen no permitido no recibe cabeceras CORS; el rate limit no se evade con `X-Forwarded-For`; el logout invalida el token en todos los procesos.

### Frente 5. Sandbox de código

- Sacar la ejecución de código del contenedor de la API.
- Usar un runner aislado (Piston, Judge0, contenedor efímero con seccomp, usuario sin privilegios, límites de CPU/memoria/tiempo y red bloqueada).
- Eliminar la ejecución de `bash` y el acceso a PHP/Python sin sandbox.
- Alinear `/api/languages` con los runtimes reales o implementar Piston de verdad.
- Añadir autenticación, cuotas por usuario y límite de casos de prueba.

**Criterio de aceptación:** el endpoint no ejecuta código en el host de la API; un intento de leer archivos o variables del sistema falla; los lenguajes anunciados responden; hay cuota por usuario.

### Frente 6. Datos y entornos

- Separar `.env` local, test y producción; el desarrollo local no debe apuntar a Neon de producción.
- Configurar una base efímera de test (Neon branch o PostgreSQL local) y `phpunit.xml` sin herencia del `.env`.
- Reemplazar `RefreshDatabase` por una estrategia segura o ejecutarla solo contra la BD de test.
- Sacar `migrate --force` del arranque; usar release phase, backups y migraciones expand-and-contract.
- Documentar restauración y retención.

**Criterio de aceptación:** `php artisan test` no puede tocar producción; existe un comando documentado para crear/destruir la BD de test; un despliegue no migra automáticamente sin control.

### Frente 7. Caché, colas y sesiones

- Sustituir `CACHE_STORE=database` por Redis (Upstash u otro) para perfiles JWT, blacklist, rate limit y estados OAuth.
- Definir `SESSION_DRIVER` explícito y evitar sesiones de BD si la API es JWT.
- Añadir worker de colas o eliminar `QUEUE_CONNECTION=database` si no hay jobs.
- Añadir `schedule:work` o un cron externo para `codelab:generate-ai-challenges`.

**Criterio de aceptación:** el scheduler corre a diario; los jobs se procesan o no hay cola; el rate limit y la blacklist funcionan entre instancias.

### Frente 8. Frontend y contratos

- Alinear timeouts con el cold start real o eliminar el cold start.
- Hacer que el reintento OAuth cubra timeouts de cliente y sea idempotente.
- Corregir el SSE: `EventSource` no puede enviar JWT; usar `fetch` con `Authorization`, cookies o token de corta vida.
- Eliminar la ruta de callback Angular duplicada o unificar el flujo.
- Revisar `localStorage.syseng_api_url` y el header `X-User-Email`.
- Unificar el idioma (`APP_LOCALE=es`) y los mensajes de error.

**Criterio de aceptación:** no hay dos flujos OAuth; el SSE entrega datos autenticados; los timeouts no abortan requests normales; los mensajes son consistentes en español.

### Frente 9. Observabilidad

- Enviar logs a stdout o a un drain externo; dejar de escribir en disco efímero.
- Bajar `LOG_LEVEL` de `debug` a `warning`/`error` en producción.
- Añadir error tracking, métricas de latencia, tasa de 5xx, cold starts y fallos OAuth.
- Corregir el health check para que devuelva error cuando Neon no responde.

**Criterio de aceptación:** una caída de Neon genera alerta; los logs sobreviven a reinicios; hay un panel de latencia y errores.

### Frente 10. CI/CD y calidad

- Añadir CI con build de Angular, tests, lint y tests de Laravel contra una BD efímera.
- Verificar el Dockerfile en CI (build + arranque + migraciones + health check).
- Fijar el package manager y el lockfile; evitar `npm install` si el proyecto usa bun.
- Añadir pruebas de contrato para `/api/languages`, OAuth con proveedor mockeado y rate limits.

**Criterio de aceptación:** un PR no se mergea si falla build, tests, lint o el smoke test del contenedor.

### Frente 11. Documentación

- Reescribir `docs/SECURITY_AND_ARCHITECTURE_MANUAL.md` para la arquitectura real Vercel + Render + Neon.
- Corregir el número de migraciones y el flujo de despliegue en `README.md`.
- Documentar variables de entorno obligatorias, dominios, callbacks OAuth y procesos de rotación.

**Criterio de aceptación:** un desarrollador nuevo puede levantar el proyecto y desplegarlo siguiendo la documentación, sin tocar producción.

---

## 7. Decisiones que debe tomar el propietario

Antes de implementar, definir:

1. **Hosting del backend:** Render de pago always-on, Railway/Fly/VPS, u otra opción.
2. **Dominio de API:** mantener el rewrite de Vercel o exponer `api.sysengacademy.site` directamente.
3. **Sesión:** cookie `HttpOnly` o JWT en memoria/localStorage con CSP; impacto en la SPA y en el flujo móvil.
4. **Ejecución de código:** Piston/Judge0 externo o runner propio aislado; lenguajes soportados.
5. **Alcance de la rotación de secretos:** qué claves se revocan y en qué orden.
6. **Estrategia de datos de test:** Neon branch, PostgreSQL local o contenedor efímero.

---

## 8. Anexo: mapa de archivos relevantes

### Backend

- `backend/routes/api.php`: rutas públicas, auth, code execution, SSE.
- `backend/routes/console.php`: scheduler de retos IA.
- `backend/bootstrap/app.php`: `trustProxies`, middleware, manejo de auth.
- `backend/config/app.php`: `APP_URL`, locale, `frontend_url`.
- `backend/config/auth.php`: guard JWT, `JWT_SECRET`, `JWT_TTL`.
- `backend/config/cors.php`: CORS `*`.
- `backend/config/database.php`: pgsql, SSL, `ATTR_EMULATE_PREPARES`.
- `backend/config/session.php`: driver `database` por defecto.
- `backend/config/logging.php`: nivel `debug` por defecto.
- `backend/config/mail.php`: mailer `log` por defecto.
- `backend/config/services.php`: clave Resend con fallback.
- `backend/app/Auth/JwtGuard.php`: validación de JWT y blacklist.
- `backend/app/Services/AuthTokenService.php`: emisión y revocación.
- `backend/app/Modules/Auth/Services/SocialAuthService.php`: state OAuth, linking, emisión de JWT.
- `backend/app/Http/Controllers/Api/SocialAuthController.php`: redirect, exchange, callback HTML.
- `backend/app/Http/Controllers/Api/CodeExecutionController.php`: ejecución local, filtros, PATH.
- `backend/app/Http/Controllers/Api/CodelabController.php`: SSE y estadísticas.
- `backend/app/Services/TransactionalMailService.php`: Resend y fallbacks.
- `backend/database/seeders/UserSeeder.php`: credenciales sembradas.
- `backend/tests/Feature/*`: tests con `RefreshDatabase`/`DatabaseTransactions`.
- `backend/phpunit.xml`: configuración de BD de test.
- `backend/Dockerfile`, `backend/docker/entrypoint.sh`, `backend/docker/supervisord.conf`, `backend/docker/nginx.conf`: runtime de producción.

### Frontend

- `frontend/src/app/core/services/api.service.ts`: base URL, timeouts, override.
- `frontend/src/app/core/services/auth.service.ts`: sesión, OAuth, warmup, mensajes.
- `frontend/src/app/core/interceptors/auth.interceptor.ts`: Bearer y `X-User-Email`.
- `frontend/src/app/features/auth/callback/oauth-callback.component.ts`: callback alterno, reintentos, `postMessage`.
- `frontend/src/app/features/auth/login/login.component.ts`: inicio de login social.
- `frontend/src/app/app.ts`: consumo de `?token=`.
- `frontend/src/app/features/codelab/codelab.service.ts`: SSE y polling.
- `frontend/src/app/features/ai-companion/ai-companion.component.ts`: clave OpenRouter embebida.
- `frontend/public/sw.js`: service worker.
- `frontend/vercel.json`, `vercel.json`: rewrites y cabeceras.

### Infraestructura y documentación

- `render.yaml`: servicio Render, variables, plan free.
- `.github/workflows/keep-alive.yml`: cron de keep-alive.
- `README.md`: arquitectura y migraciones.
- `docs/SECURITY_AND_ARCHITECTURE_MANUAL.md`: arquitectura documentada (desactualizada).

---

## 9. Anexo: resultados crudos relevantes (sin secretos)

```
Producción:
GET /api/ping (frío)      -> 200, ttfb 24.646 s
GET /api/ping (caliente)  -> 200, ttfb 0.231–0.324 s
GET /api/courses          -> 200, ttfb 0.714 s
OPTIONS /api/auth/login   -> 204, access-control-allow-origin: *
POST /api/auth/google/exchange (código falso)
  -> 400 {"success":false,"message":"... invalid_grant ... Malformed auth code ..."}
POST /api/auth/github/exchange (código falso)
  -> 400 {"success":false,"message":"... api.github.com/user ... 401 ... Bad credentials ..."}
POST /api/code/execute (PHP)      -> 200, stdout "42", exit_code 0
POST /api/code/execute (Python)   -> 200, stdout "PY_OK", exit_code 0
POST /api/code/execute (JS)       -> 200, stderr "sh: node: not found", exit_code 127
POST /api/code/execute (C)        -> 200, stderr "sh: gcc: not found", exit_code 127
POST /api/code/execute (Bash)     -> 200, stderr "sh: bash: not found", exit_code 127
GET /api/codelab/stream          -> 401 {"message":"Unauthenticated."}
GET /api/does-not-exist          -> 404 en inglés
POST /api/auth/login (vacío)     -> 422 en español
```

```
Local:
GET /api/health    -> 200, 1.36 s la primera vez, 0.74 s después
GET /api/courses   -> 200, 1.16 s
JwtGuardTest       -> 4/4 tests, 10 aserciones
bun test           -> 59/59 tests, 130 aserciones
bun run build      -> correcto
```

---

## 10. Cierre

Este documento define el estado observado y los frentes de trabajo. No incluye implementación. El agente de programación debe:

1. Confirmar las decisiones del propietario listadas en la sección 7.
2. Crear una rama de trabajo.
3. Resolver primero el aislamiento de entornos y la rotación de secretos.
4. Implementar los frentes con pruebas y CI.
5. Actualizar este documento o el manual de arquitectura al cerrar cada frente.

No se debe ejecutar ninguna acción destructiva sobre Neon ni sobre el servicio de Render sin una ventana de mantenimiento y backup verificado.

---

## 11. Estado de implementación en rama `fix/architecture-security-hardening`

Todos los frentes definidos en este análisis quedaron implementados en la rama `fix/architecture-security-hardening`.

| Frente | Estado en código | Resumen técnico implementado |
| --- | --- | --- |
| 1. Secretos y entorno aislado | Implementado | Eliminados literales de Resend, OpenRouter y contraseña admin en código/seeders (`config/services.php`, `TransactionalMailService`, `AiService`, `ai-companion.component.ts`, `UserSeeder`, `LoadSimulationService`, tests). Implementado `DatabaseSafetyGuard` y aislamiento `syseng_academy` vs `syseng_academy_test` (`phpunit.xml` con `force="true"`). |
| 2. Ejecución segura en sandbox | Implementado | Eliminado `proc_open`, filtros regex y `bash` del servidor (`LanguageRegistry`, `CodeExecutionController`). Delegado a `SandboxExecutorService` (Piston/Judge0 vía `SANDBOX_ENGINE_URL`) bajo `auth:jwt,sanctum`, tope de 20 casos, presupuesto temporal por petición, cuota diaria (`429`), `503` ante degradación y alineación dinámica de `/api/languages`. |
| 3. Sesión por cookies `HttpOnly` y OAuth PKCE | Implementado | `JwtGuard`, `AuthTokenService`, `AuthController` y `SocialAuthService`/`SocialAuthController` emiten cookies `HttpOnly` + `SameSite=Lax` (`syseng_token`, `syseng_refresh`) con rotación single-use, revocación global por usuario, `EnforceCookieCsrfOrigin`, OAuth `state` HMAC-SHA256 + `syseng_oauth_bind` + PKCE S256 + código efímero `/exchange` y `postMessage` con origen exacto. |
| 4. Frontend limpio (cookies, SSE, IA, proxy) | Implementado | Eliminado almacenamiento de JWT en `localStorage`, `?token=`, client IDs fijos y código muerto `features/auth/callback/`. Incorporado `provideAppInitializer`, `authInterceptor` (`withCredentials: true` + refresh compartido en `401`), SSE con `withCredentials`, `ai-chat.service.ts` contra backend y `proxy.conf.json` en `angular.json`. |
| 5. CSP, CORS, proxies y rate limiting | Implementado | Extraídos scripts inline de `index.html` (`analytics-init.js`, `sw-register.js`), CSP estricto en `vercel.json`/`frontend/vercel.json`/`nginx.conf`, CORS restringido por `CORS_ALLOWED_ORIGINS`, `TRUSTED_PROXIES` RFC1918, limitadores `auth-login`/`api-user` y errores JSON uniformes en español. |
| 6. Infraestructura Render, workers, logs y salud | Implementado | Actualizado `render.yaml` (`plan: starter`, `preDeployCommand: php artisan migrate --force`, `healthCheckPath: /api/health`, `ENABLE_WORKERS=true`, `LOG_CHANNEL=stderr`, `LOG_LEVEL=warning`), `/api/health` con `503` si falla DB/Redis, `phpredis` en `Dockerfile`, `RUN_MIGRATIONS_ON_BOOT=false` y `supervisord.conf`. |
| 7. Dependencias, lockfile y artefactos muertos | Implementado | Removidos `@neondatabase/serverless`, `bcryptjs` y `@types/bcryptjs` de `frontend/package.json`; eliminados `frontend/package-lock.json` y `frontend/api/`; generado `frontend/bun.lock` y actualizado `.gitignore` (`!frontend/bun.lock`). |
| 8. Corrección en `CourseSeeder` y suite de pruebas | Implementado | Corregido error de sintaxis en `CourseSeeder.php`; estabilizadas pruebas con `DatabaseTransactions` y agregadas `DatabaseSafetyGuardTest`, `SocialAuthSecurityTest`, `CodeExecutionTest` y `HardeningContractTest`. |
| 9. CI/CD y keep-alive | Implementado | Creado `.github/workflows/ci.yml` (Bun test/build + scan, PHP lint + Postgres 16 migrate/seed + `php artisan test`, Docker build + smoke test y escaneo de secretos) y ajustado `.github/workflows/keep-alive.yml` a sonda manual. |
| 10 y 11. Documentación técnica y manual de seguridad | Implementado | Actualizados [README.md](../README.md), [LICENSE](../LICENSE) y reescrito [SECURITY_AND_ARCHITECTURE_MANUAL.md](SECURITY_AND_ARCHITECTURE_MANUAL.md) conforme a la arquitectura real y sin credenciales expuestas. |

### Acciones externas pendientes del propietario (fuera del repositorio)

1. **Rotación obligatoria de credenciales**: revocar y regenerar `RESEND_API_KEY` (Resend), `AI_API_KEY` (OpenRouter), contraseña del usuario administrador en Neon, `APP_KEY`/`JWT_SECRET` (si aplica invalidar sesiones previas) y secretos OAuth si estuvieron expuestos en entornos previos.
2. **Render Dashboard**: actualizar el servicio al plan configurado (`starter`), cargar variables (`CORS_ALLOWED_ORIGINS`, `TRUSTED_PROXIES`, `SANDBOX_ENGINE_PROVIDER`, `SANDBOX_ENGINE_URL`, `SANDBOX_API_KEY`, `REDIS_URL`, `SEED_ADMIN_*`, `JWT_SECRET`, `RESEND_API_KEY`, `AI_API_KEY`) y verificar despliegue con `preDeployCommand`.
3. **Neon PostgreSQL**: confirmar habilitación de snapshots / PITR en la consola de Neon antes de promover la rama a producción.

