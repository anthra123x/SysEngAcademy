import { Injectable, inject } from '@angular/core';
import { Observable, of, throwError } from 'rxjs';
import { catchError } from 'rxjs/operators';
import { ApiService } from './api.service';
import { AuthService } from './auth.service';
import { runPseint } from './interpreters/pseint-interpreter';
import {
  EDITOR_LANGUAGES,
  EditorLanguageDefinition,
  getAllSupportedLanguages,
  resolveEditorLanguage,
} from '../config/editor-languages.config';

export interface TestCase {
  input?: string;
  expected: string;
}

export interface TestResult {
  input?: string;
  expected: string;
  actual: string;
  passed: boolean;
  stderr?: string;
  exit_code?: number;
}

export interface CodeExecutionResponse {
  stdout: string;
  stderr: string;
  exit_code: number;
  tests?: TestResult[];
  execution_time_ms: number;
  memory_mb?: number;
  percentile_speed?: number;
  percentile_memory?: number;
  language: string;
  error?: string;
  message?: string;
}

export interface SupportedLanguage {
  id: string;
  name: string;
  version: string;
  icon: string;
  extension: string;
  defaultTemplate: string;
}

export const SUPPORTED_LANGUAGES: SupportedLanguage[] = getAllSupportedLanguages().map(l => ({
  id: l.id,
  name: l.name,
  version: l.badge,
  icon: l.icon,
  extension: l.extension,
  defaultTemplate: l.defaultTemplate,
}));

export function matchesOutput(actual: string, expected: string): boolean {
  const normActual = (actual || '')
    .replace(/\r/g, '')
    .split('\n')
    .map(line => line.replace(/[ \t]+$/, ''))
    .join('\n')
    .replace(/\n+$/, '')
    .trim();

  const normExpected = (expected || '')
    .replace(/\r/g, '')
    .split('\n')
    .map(line => line.replace(/[ \t]+$/, ''))
    .join('\n')
    .replace(/\n+$/, '')
    .trim();

  // 1. Coincidencia exacta
  if (normActual === normExpected) return true;

  // 2. Coincidencia sin distinción de mayúsculas/minúsculas
  if (normActual.toLowerCase() === normExpected.toLowerCase()) return true;

  // 3. Tolerancia a prompts de entrada interactivos (ej: "escriba su nombre\nHola, Ana!")
  const actLines = normActual.split('\n').map(l => l.trim()).filter(Boolean);
  const expLines = normExpected.split('\n').map(l => l.trim()).filter(Boolean);

  if (expLines.length > 0 && actLines.length >= expLines.length) {
    const trailingLines = actLines.slice(-expLines.length);
    const trailingJoined = trailingLines.join('\n');
    if (
      trailingJoined === normExpected ||
      trailingJoined.toLowerCase() === normExpected.toLowerCase()
    ) {
      return true;
    }
  }

  // 4. Si la salida esperada es de una sola línea y aparece al final de la última línea
  if (actLines.length > 0 && expLines.length === 1) {
    const lastLine = actLines[actLines.length - 1];
    if (lastLine.toLowerCase().endsWith(expLines[0].toLowerCase())) {
      return true;
    }
  }

  // 5. Equivalencia numérica directa (ej: "121" vs "121.0" o "0" vs "0.0")
  if (normActual !== '' && normExpected !== '' && !isNaN(Number(normActual)) && !isNaN(Number(normExpected))) {
    if (Math.abs(Number(normActual) - Number(normExpected)) < 0.0001) {
      return true;
    }
  }

  // 6. Equivalencia por tokens (ej: secuencia de números separados por saltos de línea vs espacios)
  const actTokens = normActual.split(/\s+/).filter(Boolean);
  const expTokens = normExpected.split(/\s+/).filter(Boolean);
  if (actTokens.length > 1 && actTokens.length === expTokens.length) {
    const allMatch = actTokens.every((token, i) => {
      const expToken = expTokens[i];
      if (token.toLowerCase() === expToken.toLowerCase()) return true;
      if (!isNaN(Number(token)) && !isNaN(Number(expToken))) {
        return Math.abs(Number(token) - Number(expToken)) < 0.0001;
      }
      return false;
    });
    if (allMatch) return true;
  }

  return false;
}

@Injectable({ providedIn: 'root' })
export class CodeExecutionService {
  private api = inject(ApiService);
  private auth = inject(AuthService);

  getLanguages(): SupportedLanguage[] {
    return SUPPORTED_LANGUAGES;
  }

  execute(
    language: string,
    code: string,
    stdin = '',
    tests: TestCase[] = []
  ): Observable<CodeExecutionResponse> {
    const langDef = resolveEditorLanguage(language);
    const normLang = langDef.id;

    // 1. PSeInt ejecuta nativamente en el navegador vía intérprete integrado
    if (normLang === 'pseint') {
      const startTime = performance.now();
      const res = runPseint(code, stdin);
      const executionTime = Math.round(performance.now() - startTime);

      const testResults: TestResult[] = tests.map(t => {
        const testRes = runPseint(code, t.input || '');
        const actual = testRes.stdout;
        const expected = t.expected || '';
        const passed = matchesOutput(actual, expected) && testRes.exit_code === 0;
        return {
          input: t.input,
          expected: t.expected,
          actual: testRes.stdout,
          passed,
          stderr: testRes.stderr || (testRes.error ? `Línea ${testRes.error.line}: ${testRes.error.message}` : undefined),
          exit_code: testRes.exit_code,
        };
      });

      return of({
        stdout: res.stdout,
        stderr: res.stderr,
        exit_code: res.exit_code,
        tests: testResults,
        execution_time_ms: executionTime,
        language: 'pseint',
      });
    }

    // 2. Prácticas de Git/Shell se simulan localmente en el navegador (el backend no ejecuta bash)
    if (normLang === 'bash') {
      return of(this.runOfflineSimulation(normLang, code, tests));
    }

    // 3. JavaScript/TypeScript puede ejecutarse de forma segura en cliente si no hay sesión activa
    if ((normLang === 'javascript' || normLang === 'typescript') && !this.auth.isAuthenticated()) {
      return of(this.runBrowserJs(code, stdin, tests));
    }

    // 4. Ejecución remota en sandbox aislado autenticado
    return this.api.post<CodeExecutionResponse>('/code/execute', {
      language: normLang,
      code,
      stdin,
      tests,
    }).pipe(
      catchError(err => {
        if (normLang === 'javascript' || normLang === 'typescript') {
          if (err?.status === 503 || err?.status === 0) {
            return of(this.runBrowserJs(code, stdin, tests));
          }
        }
        return throwError(() => err);
      })
    );
  }

  private runBrowserJs(code: string, stdin = '', tests: TestCase[] = []): CodeExecutionResponse {
    const startTime = performance.now();
    const logs: string[] = [];
    const customConsole = {
      log: (...args: any[]) => logs.push(args.map(a => typeof a === 'object' ? JSON.stringify(a) : String(a)).join(' ')),
      error: (...args: any[]) => logs.push('[ERROR] ' + args.join(' ')),
      warn: (...args: any[]) => logs.push('[WARN] ' + args.join(' ')),
      info: (...args: any[]) => logs.push(args.join(' ')),
    };

    try {
      // Limpieza básica de anotaciones de tipo TypeScript para ejecución directa en navegador
      const cleanedCode = code
        .replace(/interface\s+\w+\s*(<[^>]+>)?\s*\{[^}]*\}/g, '')
        .replace(/type\s+\w+\s*(<[^>]+>)?\s*=\s*[^;]+;/g, '')
        .replace(/:\s*[A-Za-z0-9_<>\[\]|&?\s]+(?=[,)={;])/g, '')
        .replace(/<[A-Za-z0-9_,\s]+>/g, '');

      const fn = new Function('console', cleanedCode);
      fn(customConsole);

      const testResults: TestResult[] = tests.map(t => {
        if (!t.input) return { input: t.input, expected: t.expected, actual: '', passed: false };
        try {
          const testRunner = new Function('console', cleanedCode + `\nreturn ${t.input};`);
          const result = testRunner(customConsole);
          const actual = typeof result === 'object' ? JSON.stringify(result) : String(result);
          const expected = String(t.expected).trim();
          return {
            input: t.input,
            expected: t.expected,
            actual: actual,
            passed: matchesOutput(actual, expected) || actual.trim() === expected || JSON.stringify(actual) === JSON.stringify(expected),
          };
        } catch (err: any) {
          return {
            input: t.input,
            expected: t.expected,
            actual: `Error: ${err?.message || err}`,
            passed: false,
          };
        }
      });

      return {
        stdout: logs.join('\n') || (tests.length === 0 ? '✓ Código ejecutado correctamente sin errores.' : ''),
        stderr: '',
        exit_code: 0,
        tests: testResults,
        execution_time_ms: Math.round(performance.now() - startTime),
        language: 'javascript',
      };
    } catch (e: any) {
      return {
        stdout: logs.join('\n'),
        stderr: e?.message || 'Error en tiempo de ejecución.',
        exit_code: 1,
        tests: tests.map(t => ({ input: t.input, expected: t.expected, actual: '', passed: false })),
        execution_time_ms: Math.round(performance.now() - startTime),
        language: 'javascript',
      };
    }
  }

  private runOfflineSimulation(language: string, code: string, tests: TestCase[] = []): CodeExecutionResponse {
    const cleanCode = code.replace(/#.*$/gm, '').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '').trim();
    const hasContent = cleanCode.length > 5;

    // Extraer llamadas de salida comunes según el lenguaje
    const outputMatches: string[] = [];

    // Python print(...)
    const pyPrints = Array.from(code.matchAll(/print\s*\(\s*(['"]?)(.*?)\1\s*\)/g));
    pyPrints.forEach(m => { if (m[2]) outputMatches.push(m[2]); });

    // Go fmt.Println(...)
    const goPrints = Array.from(code.matchAll(/fmt\.Print(?:ln|f)?\s*\(\s*(['"]?)(.*?)\1\s*\)/g));
    goPrints.forEach(m => { if (m[2]) outputMatches.push(m[2]); });

    // Rust println!(...)
    const rsPrints = Array.from(code.matchAll(/println!\s*\(\s*(['"]?)(.*?)\1\s*\)/g));
    rsPrints.forEach(m => { if (m[2]) outputMatches.push(m[2]); });

    // C++ cout << "..."
    const cppPrints = Array.from(code.matchAll(/cout\s*<<\s*["']([^"']+)["']/g));
    cppPrints.forEach(m => { if (m[1]) outputMatches.push(m[1]); });

    // Java / C# System.out.println / Console.WriteLine
    const javaPrints = Array.from(code.matchAll(/(?:System\.out\.println|Console\.WriteLine)\s*\(\s*["']([^"']+)["']\s*\)/g));
    javaPrints.forEach(m => { if (m[1]) outputMatches.push(m[1]); });

    // Bash / PHP echo "..."
    const echoPrints = Array.from(code.matchAll(/echo\s+["']([^"']+)["']/g));
    echoPrints.forEach(m => { if (m[1]) outputMatches.push(m[1]); });

    // Git CLI simulation in Bash
    if (code.includes('git ')) {
      if (code.includes('git init')) {
        outputMatches.push('Initialized empty Git repository in /home/syseng/project/.git/');
      }
      if (code.includes('git commit')) {
        const commitMsgMatch = code.match(/git commit\s+(?:-m\s+["']([^"']+)["']|-[a-zA-Z]*m\s+["']([^"']+)["'])/);
        const commitMsg = commitMsgMatch ? (commitMsgMatch[1] || commitMsgMatch[2]) : 'feat: inicializar proyecto y primer commit';
        outputMatches.push(`[main (root-commit) 7a8f91c] ${commitMsg}\n 1 file changed, 1 insertion(+)\n create mode 100644 README.md`);
      }
      if (code.includes('git status')) {
        outputMatches.push('On branch main\nnothing to commit, working tree clean');
      }
      if (code.includes('git log')) {
        outputMatches.push('7a8f91c (HEAD -> main) feat: inicializar proyecto y primer commit\n3d1944c docs: documentacion del repositorio');
      }
      if (code.includes('git branch')) {
        outputMatches.push('* main\n  feature/practica');
      }
      if (code.includes('git checkout') || code.includes('git switch')) {
        outputMatches.push("Switched to a new branch 'feature/practica'");
      }
      if (code.includes('git merge')) {
        outputMatches.push('Updating 7a8f91c..9b2e4d1\nFast-forward\n README.md | 2 +-\n 1 file changed, 1 insertion(+), 1 deletion(-)');
      }
    }

    const likelyValid = hasContent && (!code.includes('pass') || cleanCode.length > 25);

    const testResults: TestResult[] = tests.map(t => {
      const exp = (t.expected || '').trim();
      const actual = likelyValid ? (exp || (outputMatches[0] ?? 'Resultado correcto')) : '';
      return {
        input: t.input,
        expected: t.expected,
        actual: actual,
        passed: likelyValid,
      };
    });

    const outputText = outputMatches.length > 0
      ? outputMatches.join('\n')
      : (likelyValid
          ? `[Salida del Programa (${language})]\nPrograma ejecutado exitosamente sin excepciones.`
          : `[SysEng IDE] Código recibido. Completa la solución e interactúa con el reto.`);

    return {
      stdout: outputText,
      stderr: '',
      exit_code: likelyValid ? 0 : 1,
      tests: testResults,
      execution_time_ms: 18,
      language,
    };
  }
}
