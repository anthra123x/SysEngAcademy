import { Injectable, inject, signal, computed } from '@angular/core';
import { Router } from '@angular/router';
import { Observable, Observer, throwError, firstValueFrom, of } from 'rxjs';
import { tap, catchError, map, shareReplay, finalize } from 'rxjs/operators';
import { ApiService } from './api.service';
import { User } from '../models';

@Injectable({ providedIn: 'root' })
export class AuthService {
  private api    = inject(ApiService);
  private router = inject(Router);

  private _user  = signal<User | null>(this.loadUser());
  readonly user  = this._user.asReadonly();
  readonly isAuthenticated = computed(() => this._user() !== null);
  readonly isAdmin         = computed(() => this._user()?.role === 'admin');
  readonly isInstructor    = computed(() => ['admin','instructor'].includes(this._user()?.role ?? ''));

  private refreshInFlight$: Observable<User> | null = null;

  constructor() {
    if (typeof window !== 'undefined') {
      try {
        // Limpiar cualquier JWT heredado en localStorage tras migración a cookies HttpOnly
        localStorage.removeItem('syseng_token');
      } catch {}
    }
  }

  private loadUser(): User | null {
    if (typeof window === 'undefined') return null;
    try {
      const stored = localStorage.getItem('syseng_user');
      return stored ? JSON.parse(stored) : null;
    } catch {
      return null;
    }
  }

  hasCachedSession(): boolean {
    return this._user() !== null;
  }

  async initializeSession(): Promise<void> {
    if (typeof window === 'undefined') return;

    const params = new URLSearchParams(window.location.search);
    const returnedFromOAuth = params.get('auth') === 'success';
    if (!this._user() && !returnedFromOAuth) {
      return;
    }

    try {
      await firstValueFrom(
        this.fetchMe().pipe(catchError(() => of(null)))
      );
    } catch {
      // Silencioso en arranque
    }
  }

  requestRegisterCode(data: { name: string; email: string; password: string; password_confirmation: string }) {
    return this.api.post<{ success: boolean; requires_verification: boolean; email: string; message: string }>('/auth/register/request-code', {
      name: data.name.trim(),
      email: data.email.trim().toLowerCase(),
      password: data.password,
      password_confirmation: data.password_confirmation,
    }, 30000).pipe(
      catchError(err => {
        const errors = err?.error?.errors;
        const firstField = errors ? (Object.values(errors)[0] as string[])?.[0] : null;
        const message = firstField
          || err?.error?.message
          || 'No se pudo enviar el código de verificación. Por favor verifica tus datos.';
        return throwError(() => ({
          error: {
            message,
            errors,
          }
        }));
      })
    );
  }

  confirmRegister(data: { email: string; code: string }) {
    return this.api.post<{ user: User; authenticated?: boolean; message: string }>('/auth/register/confirm', {
      email: data.email.trim().toLowerCase(),
      code: data.code.trim(),
    }, 30000).pipe(
      tap(res => this.setSession(res)),
      catchError(err => {
        const message = err?.error?.message || 'Código de activación inválido o expirado. Por favor intenta de nuevo.';
        return throwError(() => ({ error: { message } }));
      })
    );
  }

  resendRegisterCode(email: string) {
    return this.api.post<{ success: boolean; message: string }>('/auth/register/resend-code', {
      email: email.trim().toLowerCase(),
    }, 30000).pipe(
      catchError(err => {
        const message = err?.error?.message || 'No se pudo reenviar el código. Intenta de nuevo más tarde.';
        return throwError(() => ({ error: { message } }));
      })
    );
  }

  register(data: { name: string; email: string; password: string; password_confirmation: string }) {
    return this.requestRegisterCode(data);
  }

  login(credentials: { email: string; password: string }) {
    return this.api.post<{ user: User; authenticated?: boolean }>('/auth/login', {
      email: credentials.email,
      password: credentials.password,
    }, 30000).pipe(
      tap(res => this.setSession(res)),
      catchError(err => {
        const errors = err?.error?.errors;
        const firstField = errors ? (Object.values(errors)[0] as string[])?.[0] : null;
        const message = firstField
          || err?.error?.message
          || 'Las credenciales no son correctas. Por favor verifica tu correo y contraseña.';
        return throwError(() => ({
          error: {
            message,
            errors,
          }
        }));
      })
    );
  }

  refreshSession(): Observable<User> {
    if (this.refreshInFlight$) {
      return this.refreshInFlight$;
    }

    this.refreshInFlight$ = this.api.post<{ user: User; authenticated?: boolean }>('/auth/refresh', {}).pipe(
      tap(res => {
        if (res?.user) {
          this.setSession({ user: res.user });
        }
      }),
      map(res => res.user),
      catchError(err => {
        this.clearSession(false);
        return throwError(() => err);
      }),
      finalize(() => {
        this.refreshInFlight$ = null;
      }),
      shareReplay(1)
    );

    return this.refreshInFlight$;
  }

  verifyEmail(code: string, email?: string) {
    return this.api
      .post<{ message: string; user?: User }>('/auth/verify-email', { code, email })
      .pipe(
        tap(res => {
          if (res.user) {
            this.setSession({ user: res.user });
          }
        }),
        catchError(err => {
          const message = err?.error?.message
            || 'El código de verificación no es válido o ha expirado.';
          return throwError(() => ({ error: { message } }));
        })
      );
  }

  resendVerification(email?: string) {
    return this.api.post<{ message: string }>(
      '/auth/resend-verification',
      { email }
    ).pipe(
      catchError(err => {
        const message = err?.error?.message
          || 'No se pudo reenviar el código de verificación. Intenta de nuevo más tarde.';
        return throwError(() => ({ error: { message } }));
      })
    );
  }

  forgotPassword(email: string) {
    return this.api.post<{ message: string; sent?: boolean }>('/auth/forgot-password', {
      email: (email || '').trim().toLowerCase(),
    }).pipe(
      catchError(err => {
        const message = err?.error?.message || 'No se pudo procesar la solicitud de recuperación.';
        return throwError(() => ({ error: { message } }));
      })
    );
  }

  resetPassword(data: { email: string; code: string; password: string; password_confirmation: string }) {
    return this.api.post<{ message: string; user?: User }>('/auth/reset-password', {
      email: (data.email || '').trim().toLowerCase(),
      code: (data.code || '').trim(),
      password: data.password,
      password_confirmation: data.password_confirmation,
    }).pipe(
      catchError(err => {
        const message = err?.error?.message || 'No se pudo restablecer la contraseña. Verifica el código.';
        return throwError(() => ({ error: { message } }));
      })
    );
  }

  changePassword(data: { current_password?: string; password: string; password_confirmation: string }) {
    return this.api.post<{ message: string; user?: User }>('/auth/change-password', data).pipe(
      catchError(err => {
        const message = err?.error?.message || 'No se pudo actualizar la contraseña.';
        return throwError(() => ({ error: { message } }));
      })
    );
  }

  testEmail(email?: string) {
    return this.api.post<{ success: boolean; message: string; sent: boolean; email: string; check_code?: string }>(
      '/auth/test-email',
      { email }
    ).pipe(
      catchError(err => {
        const message = err?.error?.message || 'No se pudo enviar el correo de prueba. Por favor intenta de nuevo.';
        return throwError(() => ({ error: { message } }));
      })
    );
  }

  confirmTestEmail(data: { email?: string; code: string }) {
    return this.api.post<{ success: boolean; verified: boolean; message: string }>(
      '/auth/confirm-test-email',
      data
    ).pipe(
      catchError(err => {
        const message = err?.error?.message || 'Código de comprobación incorrecto o expirado.';
        return throwError(() => ({ error: { message } }));
      })
    );
  }

  logout() {
    this.api.post('/auth/logout').subscribe({
      complete: () => this.clearSession(true),
      error: () => this.clearSession(true),
    });
  }

  fetchMe() {
    return this.api.get<User>('/auth/me').pipe(
      tap(user => {
        this._user.set(user);
        try {
          localStorage.setItem('syseng_user', JSON.stringify(user));
        } catch {}
      }),
      catchError(err => {
        if (err?.status === 401) {
          this.clearSession(false);
        }
        return throwError(() => err);
      })
    );
  }

  private setSession(res: { user: User }) {
    try {
      localStorage.removeItem('syseng_token');
      localStorage.setItem('syseng_user', JSON.stringify(res.user));
    } catch {}
    this._user.set(res.user);
    if (typeof window !== 'undefined') {
      window.dispatchEvent(new CustomEvent('syseng-auth-login', { detail: { user: res.user } }));
    }
  }

  warmupBackend(): void {
    if (typeof window !== 'undefined') {
      try {
        fetch(`${this.api.baseUrl}/ping`, {
          method: 'GET',
          cache: 'no-store',
          keepalive: true,
        }).catch(() => {});
      } catch {}
    }
  }

  loginWithSocial(provider: 'google' | 'github', scopeType?: 'repo' | 'public_repo'): Observable<{ user: User; has_repo_scope?: boolean }> {
    return new Observable((observer: Observer<{ user: User; has_repo_scope?: boolean }>) => {
      if (typeof window === 'undefined') {
        observer.error(new Error('Entorno no disponible.'));
        return;
      }

      const usePopup = window.innerWidth >= 768;
      const params = new URLSearchParams({
        mode: usePopup ? 'popup' : 'redirect',
      });
      if (scopeType) {
        params.set('scope_type', scopeType);
      }
      if (this.isAuthenticated()) {
        params.set('intent', 'link');
      }

      // Flujo OAuth unificado generado y firmado exclusivamente por el backend
      const authUrl = `${this.api.baseUrl}/auth/${provider}/redirect?${params.toString()}`;

      if (!usePopup) {
        window.location.href = authUrl;
        return;
      }

      const width = 540;
      const height = 680;
      const left = window.screenX + (window.outerWidth - width) / 2;
      const top = window.screenY + (window.outerHeight - height) / 2;
      const windowFeatures = `toolbar=no, menubar=no, width=${width}, height=${height}, top=${top}, left=${left}`;

      let popup: Window | null = null;
      try {
        popup = window.open(authUrl, `syseng_oauth_${provider}`, windowFeatures);
      } catch {
        popup = null;
      }

      if (!popup || popup.closed || typeof popup.closed === 'undefined') {
        window.location.href = `${this.api.baseUrl}/auth/${provider}/redirect?mode=redirect${scopeType ? `&scope_type=${encodeURIComponent(scopeType)}` : ''}${this.isAuthenticated() ? '&intent=link' : ''}`;
        return;
      }

      const allowedOrigin = window.location.origin;

      const messageListener = (event: MessageEvent) => {
        // Rechazar cualquier mensaje que no provenga exactamente del origen de la aplicación
        if (event.origin !== allowedOrigin) {
          return;
        }

        if (event.data?.type === 'SYSENG_OAUTH_SUCCESS') {
          cleanup();
          const hasRepoScope = Boolean(event.data.has_repo_scope);
          this.fetchMe().subscribe({
            next: user => {
              this.setSession({ user });
              observer.next({ user, has_repo_scope: hasRepoScope });
              observer.complete();
            },
            error: () => {
              observer.error(new Error('No se pudo verificar la sesión tras autenticar.'));
            },
          });
        } else if (event.data?.type === 'SYSENG_OAUTH_ERROR') {
          cleanup();
          observer.error(new Error(event.data.message || 'Error durante la autenticación social.'));
        }
      };

      const checkInterval = setInterval(() => {
        if (popup && popup.closed) {
          cleanup();
        }
      }, 800);

      const cleanup = () => {
        window.removeEventListener('message', messageListener);
        clearInterval(checkInterval);
      };

      window.addEventListener('message', messageListener);
    });
  }

  getSocialStatus(): Observable<{
    google: { connected: boolean; nickname?: string; avatar_url?: string };
    github: {
      connected: boolean;
      nickname?: string;
      avatar_url?: string;
      has_repo_scope: boolean;
      syncs_count?: number;
      xp_earned?: number;
      recent_syncs?: {
        title: string;
        created_at: string;
        repo_url?: string;
        commit_url?: string;
        file_url?: string;
        repo_name?: string;
      }[];
    };
  }> {
    return this.api.get('/auth/social/status');
  }

  disconnectSocial(provider: 'google' | 'github'): Observable<{ success: boolean; message: string }> {
    return this.api.delete(`/auth/social/${provider}`);
  }

  clearSession(redirect = false) {
    try {
      localStorage.removeItem('syseng_token');
      localStorage.removeItem('syseng_user');
    } catch {}
    this._user.set(null);
    if (redirect) {
      this.router.navigate(['/']);
    }
  }

  // Diagnóstico onboarding — estado local no sensible de UI
  isDiagnosticCompleted(email?: string): boolean {
    if (typeof window === 'undefined') return true;
    try {
      const targetEmail = (email || this._user()?.email || 'guest').toLowerCase().trim();
      const userKey = `syseng_${targetEmail}_diagnostic_completed`;
      const val = localStorage.getItem(userKey);
      return val === 'true';
    } catch {
      return false;
    }
  }

  saveDiagnosticResult(result: any, email?: string) {
    if (typeof window === 'undefined') return;
    const targetEmail = (email || this._user()?.email || 'guest').toLowerCase().trim();
    localStorage.setItem(`syseng_${targetEmail}_diagnostic_completed`, 'true');
    localStorage.setItem(`syseng_${targetEmail}_diagnostic_result`, JSON.stringify(result));
  }

  getDiagnosticResult(email?: string): any | null {
    if (typeof window === 'undefined') return null;
    try {
      const targetEmail = (email || this._user()?.email || 'guest').toLowerCase().trim();
      const raw = localStorage.getItem(`syseng_${targetEmail}_diagnostic_result`);
      return raw ? JSON.parse(raw) : null;
    } catch {
      return null;
    }
  }
}
