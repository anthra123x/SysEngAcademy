import { HttpInterceptorFn, HttpErrorResponse } from '@angular/common/http';
import { inject } from '@angular/core';
import { catchError, switchMap, throwError } from 'rxjs';
import { AuthService } from '../services/auth.service';

const AUTH_SKIP_REFRESH_PATHS = [
  '/auth/login',
  '/auth/register',
  '/auth/refresh',
  '/auth/logout',
  '/auth/forgot-password',
  '/auth/reset-password',
];

export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const authService = inject(AuthService);

  const credReq = req.withCredentials
    ? req
    : req.clone({ withCredentials: true });

  return next(credReq).pipe(
    catchError((error: HttpErrorResponse) => {
      const shouldSkipRefresh = AUTH_SKIP_REFRESH_PATHS.some(p => credReq.url.includes(p));

      if (error.status === 401 && !shouldSkipRefresh && authService.hasCachedSession()) {
        return authService.refreshSession().pipe(
          switchMap(() => next(credReq)),
          catchError(() => {
            authService.clearSession(false);
            return throwError(() => error);
          })
        );
      }

      if (error.status === 401 && credReq.url.includes('/auth/me')) {
        authService.clearSession(false);
      }

      return throwError(() => error);
    })
  );
};
