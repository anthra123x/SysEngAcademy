import { Injectable, inject, isDevMode } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, timer } from 'rxjs';
import { retry, timeout } from 'rxjs/operators';

@Injectable({ providedIn: 'root' })
export class ApiService {
  readonly baseUrl = this.resolveBaseUrl();
  readonly isStandalone = false;
  private http = inject(HttpClient);

  private resolveBaseUrl(): string {
    if (typeof window !== 'undefined' && isDevMode()) {
      const host = window.location.hostname;
      const port = window.location.port;
      if ((host === 'localhost' || host === '127.0.0.1') && port !== '4200') {
        return 'http://localhost:8000/api';
      }
    }

    return '/api';
  }

  get<T>(path: string, params?: Record<string, unknown>, timeoutMs: number = 30000): Observable<T> {
    let httpParams = new HttpParams();
    if (params) {
      Object.entries(params).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') {
          httpParams = httpParams.set(k, String(v));
        }
      });
    }
    return this.http.get<T>(`${this.baseUrl}${path}`, {
      params: httpParams,
      withCredentials: true,
    }).pipe(
      timeout(timeoutMs),
      retry({
        count: 1,
        delay: (err) => {
          const transient = err?.name === 'TimeoutError' || err?.status === 502 || err?.status === 504;
          if (!transient) throw err;
          return timer(1200);
        },
      })
    );
  }

  post<T>(path: string, body?: unknown, timeoutMs: number = 35000): Observable<T> {
    return this.http.post<T>(`${this.baseUrl}${path}`, body, { withCredentials: true }).pipe(
      timeout(timeoutMs)
    );
  }

  put<T>(path: string, body?: unknown, timeoutMs: number = 30000): Observable<T> {
    return this.http.put<T>(`${this.baseUrl}${path}`, body, { withCredentials: true }).pipe(
      timeout(timeoutMs)
    );
  }

  patch<T>(path: string, body?: unknown, timeoutMs: number = 30000): Observable<T> {
    return this.http.patch<T>(`${this.baseUrl}${path}`, body, { withCredentials: true }).pipe(
      timeout(timeoutMs)
    );
  }

  delete<T>(path: string, timeoutMs: number = 30000): Observable<T> {
    return this.http.delete<T>(`${this.baseUrl}${path}`, { withCredentials: true }).pipe(
      timeout(timeoutMs)
    );
  }
}
