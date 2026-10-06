# Hito 1B: Plan de implementación de los cimientos de la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** construir la web Next.js 16 de Gesfar con:
- tema propio MUI 7;
- login con NextAuth contra la API de Sanctum;
- recuperar y crear contraseña;
- layout de cliente con menú filtrado por permisos;
- la plataforma del Super-administrador (clientes y solicitudes de demo) funcionando de extremo a extremo contra la API del hito 1A.

**Arquitectura:**
- App Router con tres grupos de rutas: `(auth)` (login y contraseñas), `(app)` (cliente) y `(platform)` (bajo `/platform`).
- La protección se hace **en el servidor**, en los layouts (`requireTenantSession` y `requirePlatformSession`).
- Los datos de la API van con TanStack Query, mediante un `useApi()` que crea un Axios con el token de Sanctum guardado en la sesión de NextAuth.
- Todos los errores se normalizan a `ApiError {status, code, message, fieldErrors}`. Los 422 se pintan en el campo del formulario con `applyFieldErrors`.
- Todos los textos salen de `src/i18n/es.ts`.

**Stack técnico:** Next.js 16, React 19, TypeScript estricto, MUI 7 (+ MUI X Data Grid 8), TanStack Query 5, NextAuth 4, React Hook Form 7, Zod 4, notistack, Axios, Vitest y Testing Library.

**Especificación:** `docs/superpowers/specs/2026-10-06-gesfar-fase1-design.md` (§2.3, §3.3, §4.1, §6 y §10.1). La API de la que depende es `docs/superpowers/plans/2026-10-06-hito1a-cimientos-api.md`, que debe estar terminada antes de la tarea 8 de este plan.

## Restricciones globales

- TypeScript `strict: true`. **Prohibido** `ignoreBuildErrors`, `any` explícito y `@ts-ignore`.
- Una sola librería de avisos (**notistack**). Sin Redux. Sin Tailwind.
- Todos los textos visibles salen de `src/i18n/es.ts`. No se escriben textos sueltos en los componentes.
- Contrato de la API:
  - Respuesta correcta: `{data}`. Listados: `{data, meta: {current_page, per_page, total, last_page}}`.
  - Error: `{message, code, errors?}`.
  - URL base: `NEXT_PUBLIC_API_URL` (por ejemplo `http://localhost:8000/api`).
- **La sesión de NextAuth** expone `session.accessToken: string` y `session.account: SessionData`:
  ```
  SessionData = {
    user: {id, name, last_name, email, is_superadmin},
    tenant: {id, name, status} | null,
    roles: string[],
    permissions: string[],
    pharmacies: {id, name}[]
  }
  ```
- **Protección de rutas:** solo en los layouts de servidor. La interfaz oculta lo que el usuario no puede hacer, pero quien decide es la API.
- **Fechas:** se muestran en `Europe/Madrid` y formato `es-ES`.
- Gestor de paquetes: **pnpm**. Todos los comandos se ejecutan desde `/Users/pomo/Documents/App/farmacias/web` salvo que se diga otra cosa.
- Commits convencionales en español (`feat(web): …`), terminados en:
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  ```

## Puntos de atención en la revisión

1. **API caída o sin red.** Ninguna pantalla se queda en blanco ni rompe: el error se normaliza a `NETWORK_ERROR` con el texto "No se puede conectar con el servidor" (tarea 2).
2. **Token revocado a mitad de sesión** (cliente suspendido, contraseña cambiada). El primer 401 cierra la sesión y lleva al login; no se queda en un bucle de peticiones (tareas 2 y 3).
3. **Enlace de contraseña incompleto o caducado.** Si falta `token` o `email` en la URL, se muestra el aviso de enlace no válido. Si la API responde 422 en `token`, se muestra el mensaje de la API y un enlace para pedir uno nuevo (tarea 4).
4. **Super-administrador que entra en `/`, o usuario de cliente que entra en `/platform`.** Se redirige a su zona y nunca ve la otra (tarea 5).
5. **Errores 422 con claves anidadas** (`owner.email`). Se pintan en el campo correcto del formulario, y si no corresponden a ningún campo salen como aviso (tareas 2 y 6).

---

### Tarea 1: Esqueleto Next.js, herramientas y CI

**Archivos:**
- Crear: `web/` (create-next-app), `web/vitest.config.mts`, `web/vitest.setup.ts`, `web/.prettierrc.json`, `web/.env.example`, `web/src/lib/format.ts`, `web/src/i18n/es.ts`, `.github/workflows/web.yml`
- Modificar: `web/package.json` (scripts), `web/eslint.config.mjs`, `web/tsconfig.json`
- Test: `web/src/lib/format.test.ts`

**Interfaces:**
- Produce:
  - `formatDateTime(iso: string | null | undefined): string` y `formatDate(iso: string | null | undefined): string`. Ambas devuelven `'—'` si el valor es nulo.
  - `es`: diccionario de textos (objeto `as const`).
  - Scripts `pnpm lint`, `pnpm typecheck`, `pnpm test`, `pnpm build` y `pnpm format`.

- [ ] **Paso 1: Crear el proyecto e instalar las dependencias**

```bash
cd /Users/pomo/Documents/App/farmacias
pnpm create next-app@16 web --ts --eslint --app --src-dir --import-alias "@/*" --use-pnpm --no-tailwind --turbopack --yes
cd web
pnpm add @mui/material@^7 @mui/icons-material@^7 @mui/material-nextjs@^7 @mui/x-data-grid@^8 @emotion/react @emotion/styled @emotion/cache \
  @tanstack/react-query axios next-auth@^4 react-hook-form zod @hookform/resolvers notistack
pnpm add -D vitest @vitejs/plugin-react vite-tsconfig-paths jsdom @testing-library/react @testing-library/dom @testing-library/user-event @testing-library/jest-dom prettier eslint-config-prettier
rm -rf src/app/page.module.css public/*.svg
```

- [ ] **Paso 2: Configurar las herramientas**

En `web/package.json`, `"scripts"`:

```json
"dev": "next dev --turbopack",
"build": "next build",
"start": "next start",
"lint": "eslint .",
"typecheck": "tsc --noEmit",
"test": "vitest run",
"test:watch": "vitest",
"format": "prettier --write ."
```

`web/.prettierrc.json`:

```json
{ "semi": false, "singleQuote": true, "printWidth": 120, "trailingComma": "es5", "arrowParens": "avoid" }
```

En `web/eslint.config.mjs`, añadir `prettier` como última entrada del array exportado (`import prettier from 'eslint-config-prettier'`) y la regla:

```js
{ rules: { '@typescript-eslint/no-explicit-any': 'error', '@typescript-eslint/consistent-type-imports': 'error' } }
```

En `web/tsconfig.json`, asegurar `"strict": true` y añadir `"types": ["vitest/globals", "@testing-library/jest-dom"]` dentro de `compilerOptions`.

`web/vitest.config.mts`:

```ts
import react from '@vitejs/plugin-react'
import tsconfigPaths from 'vite-tsconfig-paths'
import { defineConfig } from 'vitest/config'

export default defineConfig({
  plugins: [tsconfigPaths(), react()],
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./vitest.setup.ts'],
    include: ['src/**/*.test.{ts,tsx}'],
  },
})
```

`web/vitest.setup.ts`:

```ts
import '@testing-library/jest-dom/vitest'
```

`web/.env.example` (copiarlo también a `web/.env.local`):

```dotenv
NEXT_PUBLIC_API_URL=http://localhost:8000/api
NEXTAUTH_URL=http://localhost:3000
NEXTAUTH_SECRET=cambia-esto-por-un-valor-aleatorio-largo
```

- [ ] **Paso 3: Diccionario de textos**

`web/src/i18n/es.ts`:

```ts
export const es = {
  app: { name: 'Gesfar', platformName: 'Plataforma Gesfar' },
  common: {
    save: 'Guardar',
    cancel: 'Cancelar',
    confirm: 'Confirmar',
    search: 'Buscar',
    loading: 'Cargando…',
    empty: '—',
    all: 'Todos',
    back: 'Volver',
    logout: 'Cerrar sesión',
    status: 'Estado',
    createdAt: 'Fecha de alta',
    actions: 'Acciones',
  },
  validation: {
    required: 'Este campo es obligatorio.',
    email: 'Introduce un email válido.',
    max: (n: number) => `Máximo ${n} caracteres.`,
    passwordRules: 'La contraseña debe tener al menos 8 caracteres, con letras y números.',
    passwordMismatch: 'Las contraseñas no coinciden.',
  },
  errors: {
    network: 'No se puede conectar con el servidor. Comprueba tu conexión e inténtalo de nuevo.',
    generic: 'Ha ocurrido un error inesperado. Inténtalo de nuevo.',
  },
  auth: {
    login: {
      title: 'Accede a Gesfar',
      subtitle: 'Gestión farmacéutica para tu farmacia',
      email: 'Email',
      password: 'Contraseña',
      submit: 'Entrar',
      forgot: '¿Has olvidado tu contraseña?',
    },
    forgot: {
      title: 'Recupera tu contraseña',
      subtitle: 'Te enviaremos un enlace para crear una nueva.',
      submit: 'Enviar enlace',
      backToLogin: 'Volver al acceso',
    },
    password: {
      setTitle: 'Crea tu contraseña',
      resetTitle: 'Nueva contraseña',
      password: 'Contraseña',
      confirmation: 'Repite la contraseña',
      submit: 'Guardar contraseña',
      invalidLink: 'El enlace no es válido. Solicita uno nuevo.',
      requestNew: 'Solicitar un enlace nuevo',
      goToLogin: 'Ir al acceso',
    },
    errors: {
      invalidCredentials: 'Email o contraseña incorrectos.',
      userDisabled: 'Tu usuario está desactivado. Contacta con el responsable de tu farmacia.',
      tenantSuspended: 'La cuenta de tu farmacia no está activa. Contacta con soporte.',
      tooManyRequests: 'Demasiados intentos. Espera un minuto e inténtalo de nuevo.',
      generic: 'No se ha podido iniciar sesión. Inténtalo de nuevo.',
    },
  },
  nav: { home: 'Inicio', tenants: 'Clientes', demoRequests: 'Solicitudes de demo' },
  home: {
    greeting: (name: string) => `Hola, ${name}`,
    pharmacies: 'Tus farmacias',
    noPharmacies: 'Todavía no tienes farmacias asignadas.',
  },
  platform: {
    tenants: {
      title: 'Clientes',
      new: 'Nuevo cliente',
      name: 'Nombre comercial',
      cif: 'CIF',
      contactEmail: 'Email de contacto',
      contactPhone: 'Teléfono de contacto',
      notes: 'Notas internas',
      pharmacies: 'Farmacias',
      users: 'Usuarios',
      sectionTenant: 'Cliente',
      sectionPharmacy: 'Primera farmacia',
      sectionOwner: 'Titular',
      pharmacyName: 'Nombre de la farmacia',
      nif: 'NIF',
      address: 'Dirección',
      city: 'Ciudad',
      province: 'Provincia',
      zipCode: 'Código postal',
      phone: 'Teléfono',
      ownerName: 'Nombre',
      ownerLastName: 'Apellidos',
      ownerEmail: 'Email del titular',
      ownerHelp: 'Recibirá un email para crear su contraseña.',
      create: 'Dar de alta',
      created: 'Cliente creado. El titular ha recibido un email para crear su contraseña.',
      updated: 'Datos del cliente guardados.',
      fromDemo: (pharmacy: string) => `Alta a partir de la solicitud de demo de ${pharmacy}`,
      status: { active: 'Activo', suspended: 'Suspendido', cancelled: 'Baja' },
      actions: {
        suspend: 'Suspender',
        reactivate: 'Reactivar',
        cancel: 'Dar de baja',
        suspendConfirm: 'Los usuarios de este cliente perderán el acceso inmediatamente. ¿Suspender?',
        reactivateConfirm: 'Los usuarios de este cliente podrán volver a entrar. ¿Reactivar?',
        cancelConfirm: 'El cliente quedará dado de baja y sus usuarios perderán el acceso. ¿Continuar?',
        done: 'Estado del cliente actualizado.',
      },
    },
    demoRequests: {
      title: 'Solicitudes de demo',
      contactName: 'Contacto',
      pharmacyName: 'Farmacia',
      email: 'Email',
      phone: 'Teléfono',
      province: 'Provincia',
      numPharmacies: 'Nº farmacias',
      message: 'Mensaje',
      internalNotes: 'Notas internas',
      convert: 'Convertir en cliente',
      updated: 'Solicitud actualizada.',
      status: { new: 'Nueva', contacted: 'Contactada', converted: 'Convertida', discarded: 'Descartada' },
    },
  },
} as const
```

- [ ] **Paso 4: Escribir la prueba que falla**

`web/src/lib/format.test.ts`:

```ts
import { formatDate, formatDateTime } from './format'

describe('format', () => {
  it('formatea en horario de Madrid', () => {
    expect(formatDateTime('2026-07-01T10:30:00Z')).toBe('01/07/2026, 12:30')
    expect(formatDate('2026-01-15T23:30:00Z')).toBe('16/01/2026')
  })

  it('devuelve un guion si no hay fecha', () => {
    expect(formatDateTime(null)).toBe('—')
    expect(formatDate(undefined)).toBe('—')
  })
})
```

- [ ] **Paso 5: Ejecutar la prueba y comprobar que falla**

Ejecutar: `pnpm test`
Resultado esperado: FAIL con `Failed to resolve import "./format"`.

- [ ] **Paso 6: Implementar**

`web/src/lib/format.ts`:

```ts
const TIME_ZONE = 'Europe/Madrid'

const dateTimeFormatter = new Intl.DateTimeFormat('es-ES', {
  timeZone: TIME_ZONE,
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
})

const dateFormatter = new Intl.DateTimeFormat('es-ES', { timeZone: TIME_ZONE, day: '2-digit', month: '2-digit', year: 'numeric' })

export function formatDateTime(iso: string | null | undefined): string {
  return iso ? dateTimeFormatter.format(new Date(iso)) : '—'
}

export function formatDate(iso: string | null | undefined): string {
  return iso ? dateFormatter.format(new Date(iso)) : '—'
}
```

- [ ] **Paso 7: Ejecutar las pruebas, el lint y la comprobación de tipos**

Ejecutar: `pnpm test && pnpm lint && pnpm typecheck`
Resultado esperado: todo en verde.

- [ ] **Paso 8: Workflow de CI**

`.github/workflows/web.yml` (en la raíz del repositorio):

```yaml
name: Web

on:
  push:
    branches: [main, develop]
    paths: ['web/**', '.github/workflows/web.yml']
  pull_request:
    paths: ['web/**', '.github/workflows/web.yml']

jobs:
  check:
    runs-on: ubuntu-latest
    defaults:
      run:
        working-directory: web
    steps:
      - uses: actions/checkout@v4
      - uses: pnpm/action-setup@v4
        with:
          package_json_file: web/package.json
      - uses: actions/setup-node@v4
        with:
          node-version: 22
          cache: pnpm
          cache-dependency-path: web/pnpm-lock.yaml
      - run: pnpm install --frozen-lockfile
      - run: pnpm lint
      - run: pnpm typecheck
      - run: pnpm test
      - run: pnpm build
        env:
          NEXT_PUBLIC_API_URL: https://api.example.test/api
          NEXTAUTH_URL: http://localhost:3000
          NEXTAUTH_SECRET: ci-secret-not-used-in-production
```

Si `package.json` no tiene `packageManager`, añadirlo con la versión local de pnpm (`pnpm -v`), por ejemplo `"packageManager": "pnpm@11.8.0"`.

- [ ] **Paso 9: Commit**

```bash
cd /Users/pomo/Documents/App/farmacias
git add web .github/workflows/web.yml
git commit -m "chore(web): esqueleto Next.js 16 con MUI, Vitest, diccionario es y CI

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: Cliente de la API y errores normalizados

**Archivos:**
- Crear: `web/src/lib/api/types.ts`, `web/src/lib/api/errors.ts`, `web/src/lib/api/client.ts`, `web/src/lib/api/fieldErrors.ts`
- Test: `web/src/lib/api/errors.test.ts`, `web/src/lib/api/fieldErrors.test.ts`

**Interfaces:**
- Produce:
  - Tipos: `Paginated<T>`, `SessionData`, `TenantStatus`, `Tenant`, `DemoRequestStatus` y `DemoRequest`.
  - `class ApiError extends Error { status: number; code: string; fieldErrors: Record<string, string[]> }`.
  - `toApiError(error: unknown): ApiError`.
  - `API_URL: string`.
  - `createApiClient(options?: { token?: string; onUnauthorized?: () => void }): AxiosInstance`. Rechaza siempre con `ApiError`.
  - `publicApi: AxiosInstance`.
  - `applyFieldErrors<T>(error: ApiError, setError: UseFormSetError<T>, fields: readonly Path<T>[]): boolean`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/lib/api/errors.test.ts`:

```ts
import { AxiosError, AxiosHeaders, type InternalAxiosRequestConfig } from 'axios'

import { es } from '@/i18n/es'

import { ApiError, toApiError } from './errors'

function axiosErrorWith(status: number, data: unknown): AxiosError {
  const config = { headers: new AxiosHeaders() } as InternalAxiosRequestConfig

  return new AxiosError('fail', 'ERR_BAD_REQUEST', config, {}, { status, statusText: '', data, headers: {}, config })
}

describe('toApiError', () => {
  it('lee message, code y errors del formato de la API', () => {
    const error = toApiError(
      axiosErrorWith(422, {
        message: 'Los datos enviados no son válidos.',
        code: 'VALIDATION_FAILED',
        errors: { 'owner.email': ['Ya existe.'] },
      })
    )

    expect(error).toBeInstanceOf(ApiError)
    expect(error.status).toBe(422)
    expect(error.code).toBe('VALIDATION_FAILED')
    expect(error.message).toBe('Los datos enviados no son válidos.')
    expect(error.fieldErrors).toEqual({ 'owner.email': ['Ya existe.'] })
  })

  it('convierte un fallo de red en NETWORK_ERROR', () => {
    const error = toApiError(new AxiosError('Network Error', 'ERR_NETWORK'))

    expect(error.status).toBe(0)
    expect(error.code).toBe('NETWORK_ERROR')
    expect(error.message).toBe(es.errors.network)
  })

  it('usa valores genéricos si la respuesta no tiene el formato esperado', () => {
    const error = toApiError(axiosErrorWith(502, '<html>Bad gateway</html>'))

    expect(error.code).toBe('HTTP_ERROR')
    expect(error.message).toBe(es.errors.generic)
    expect(error.fieldErrors).toEqual({})
  })

  it('devuelve la misma instancia si ya es ApiError', () => {
    const original = new ApiError(403, 'FORBIDDEN', 'No')

    expect(toApiError(original)).toBe(original)
  })
})
```

`web/src/lib/api/fieldErrors.test.ts`:

```ts
import { ApiError } from './errors'
import { applyFieldErrors } from './fieldErrors'

type Form = { owner: { email: string }; tenant: { name: string } }

describe('applyFieldErrors', () => {
  it('pinta los errores de claves anidadas en su campo', () => {
    const setError = vi.fn()
    const error = new ApiError(422, 'VALIDATION_FAILED', 'x', { 'owner.email': ['Ya existe.', 'Otro'] })

    const applied = applyFieldErrors<Form>(error, setError, ['owner.email', 'tenant.name'])

    expect(applied).toBe(true)
    expect(setError).toHaveBeenCalledWith('owner.email', { type: 'server', message: 'Ya existe.' })
  })

  it('ignora claves que no son campos del formulario', () => {
    const setError = vi.fn()
    const error = new ApiError(422, 'VALIDATION_FAILED', 'x', { demo_request_id: ['No válido'] })

    expect(applyFieldErrors<Form>(error, setError, ['owner.email'])).toBe(false)
    expect(setError).not.toHaveBeenCalled()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib/api`
Resultado esperado: FAIL con `Failed to resolve import "./errors"`.

- [ ] **Paso 3: Implementar**

`web/src/lib/api/types.ts`:

```ts
export type Paginated<T> = {
  data: T[]
  meta: { current_page: number; per_page: number; total: number; last_page: number }
}

export type TenantStatus = 'active' | 'suspended' | 'cancelled'

export type SessionData = {
  user: { id: number; name: string; last_name: string | null; email: string; is_superadmin: boolean }
  tenant: { id: number; name: string; status: TenantStatus } | null
  roles: string[]
  permissions: string[]
  pharmacies: { id: number; name: string }[]
}

export type Tenant = {
  id: number
  name: string
  cif: string | null
  contact_email: string
  contact_phone: string | null
  status: TenantStatus
  notes: string | null
  suspended_at: string | null
  cancelled_at: string | null
  created_at: string
  pharmacies_count: number
  users_count: number
}

export type DemoRequestStatus = 'new' | 'contacted' | 'converted' | 'discarded'

export type DemoRequest = {
  id: number
  contact_name: string
  pharmacy_name: string
  email: string
  phone: string
  province: string | null
  num_pharmacies: number | null
  message: string | null
  status: DemoRequestStatus
  internal_notes: string | null
  tenant_id: number | null
  created_at: string
}
```

`web/src/lib/api/errors.ts`:

```ts
import { isAxiosError } from 'axios'

import { es } from '@/i18n/es'

export type FieldErrors = Record<string, string[]>

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string,
    message: string,
    public readonly fieldErrors: FieldErrors = {}
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

type ErrorBody = { message?: unknown; code?: unknown; errors?: unknown }

function isFieldErrors(value: unknown): value is FieldErrors {
  return (
    typeof value === 'object' &&
    value !== null &&
    Object.values(value).every(messages => Array.isArray(messages) && messages.every(m => typeof m === 'string'))
  )
}

export function toApiError(error: unknown): ApiError {
  if (error instanceof ApiError) return error

  if (isAxiosError(error)) {
    if (!error.response) return new ApiError(0, 'NETWORK_ERROR', es.errors.network)

    const body: ErrorBody = typeof error.response.data === 'object' && error.response.data !== null ? error.response.data : {}

    return new ApiError(
      error.response.status,
      typeof body.code === 'string' ? body.code : 'HTTP_ERROR',
      typeof body.message === 'string' ? body.message : es.errors.generic,
      isFieldErrors(body.errors) ? body.errors : {}
    )
  }

  return new ApiError(0, 'UNKNOWN', es.errors.generic)
}
```

`web/src/lib/api/client.ts`:

```ts
import axios, { type AxiosInstance } from 'axios'

import { toApiError } from './errors'

export const API_URL = process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8000/api'

type ClientOptions = { token?: string; onUnauthorized?: () => void }

export function createApiClient({ token, onUnauthorized }: ClientOptions = {}): AxiosInstance {
  const instance = axios.create({ baseURL: API_URL, headers: { Accept: 'application/json' }, timeout: 20_000 })

  instance.interceptors.request.use(config => {
    if (token) config.headers.Authorization = `Bearer ${token}`

    return config
  })

  instance.interceptors.response.use(
    response => response,
    (error: unknown) => {
      const apiError = toApiError(error)

      if (apiError.status === 401 && token) onUnauthorized?.()

      return Promise.reject(apiError)
    }
  )

  return instance
}

export const publicApi = createApiClient()
```

`web/src/lib/api/fieldErrors.ts`:

```ts
import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'

import type { ApiError } from './errors'

/**
 * Pinta los 422 de la API en los campos del formulario. Devuelve false si ningún error correspondía a un campo.
 */
export function applyFieldErrors<T extends FieldValues>(
  error: ApiError,
  setError: UseFormSetError<T>,
  fields: readonly Path<T>[]
): boolean {
  let applied = false

  for (const [key, messages] of Object.entries(error.fieldErrors)) {
    const field = fields.find(f => f === key)

    if (field && messages[0]) {
      setError(field, { type: 'server', message: messages[0] })
      applied = true
    }
  }

  return applied
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): cliente de API con errores normalizados y mapeo de 422 a formularios

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: NextAuth, sesión, guardas de servidor y providers

**Archivos:**
- Crear:
  - `web/src/types/next-auth.d.ts`
  - `web/src/lib/auth/loginErrors.ts`, `web/src/lib/auth/options.ts`, `web/src/lib/auth/session.ts`, `web/src/lib/auth/permissions.ts`, `web/src/lib/auth/usePermissions.ts`
  - `web/src/lib/api/useApi.ts`
  - `web/src/app/api/auth/[...nextauth]/route.ts`
  - `web/src/theme/theme.ts`, `web/src/app/providers.tsx`
- Modificar: `web/src/app/layout.tsx`
- Test: `web/src/lib/auth/loginErrors.test.ts`, `web/src/lib/auth/permissions.test.ts`

**Interfaces:**
- Consume: `API_URL`, `createApiClient` y `SessionData` (tarea 2).
- Produce:
  - `authOptions: NextAuthOptions`.
  - `session.accessToken: string` y `session.account: SessionData`.
  - `loginErrorMessage(code: string | null | undefined): string`.
  - `hasAny(permissions: readonly string[], required?: string | readonly string[]): boolean`.
  - `usePermissions(): { permissions: string[]; can: (required?: string | readonly string[]) => boolean }`.
  - `useApi(): AxiosInstance`.
  - Server-only:
    - `getSession(): Promise<Session | null>`
    - `requireTenantSession(): Promise<Session>`
    - `requirePlatformSession(): Promise<Session>`
    - `redirectIfAuthenticated(): Promise<void>`
  - `<Providers session={Session | null}>`, que monta SessionProvider, QueryClient, el tema MUI y notistack.
  - `theme`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/lib/auth/loginErrors.test.ts`:

```ts
import { es } from '@/i18n/es'

import { loginErrorMessage } from './loginErrors'

describe('loginErrorMessage', () => {
  it.each([
    ['INVALID_CREDENTIALS', es.auth.errors.invalidCredentials],
    ['USER_DISABLED', es.auth.errors.userDisabled],
    ['TENANT_SUSPENDED', es.auth.errors.tenantSuspended],
    ['TOO_MANY_REQUESTS', es.auth.errors.tooManyRequests],
    ['VALIDATION_FAILED', es.auth.errors.invalidCredentials],
    ['CredentialsSignin', es.auth.errors.generic],
    [undefined, es.auth.errors.generic],
  ])('%s → mensaje en español', (code, expected) => {
    expect(loginErrorMessage(code)).toBe(expected)
  })
})
```

`web/src/lib/auth/permissions.test.ts`:

```ts
import { hasAny } from './permissions'

describe('hasAny', () => {
  const perms = ['users.view', 'centers.view']

  it('sin requisito siempre permite', () => {
    expect(hasAny(perms)).toBe(true)
    expect(hasAny(perms, [])).toBe(true)
  })

  it('comprueba un permiso o cualquiera de una lista', () => {
    expect(hasAny(perms, 'users.view')).toBe(true)
    expect(hasAny(perms, 'roles.manage')).toBe(false)
    expect(hasAny(perms, ['roles.manage', 'centers.view'])).toBe(true)
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib/auth`
Resultado esperado: FAIL con `Failed to resolve import "./loginErrors"`.

- [ ] **Paso 3: Implementar las funciones puras**

`web/src/lib/auth/loginErrors.ts`:

```ts
import { es } from '@/i18n/es'

export function loginErrorMessage(code: string | null | undefined): string {
  switch (code) {
    case 'INVALID_CREDENTIALS':
    case 'VALIDATION_FAILED':
      return es.auth.errors.invalidCredentials
    case 'USER_DISABLED':
      return es.auth.errors.userDisabled
    case 'TENANT_SUSPENDED':
      return es.auth.errors.tenantSuspended
    case 'TOO_MANY_REQUESTS':
      return es.auth.errors.tooManyRequests
    default:
      return es.auth.errors.generic
  }
}
```

`web/src/lib/auth/permissions.ts`:

```ts
export function hasAny(permissions: readonly string[], required?: string | readonly string[]): boolean {
  if (required === undefined) return true

  const list = typeof required === 'string' ? [required] : required

  return list.length === 0 || list.some(permission => permissions.includes(permission))
}
```

- [ ] **Paso 4: Implementar NextAuth y la sesión**

`web/src/types/next-auth.d.ts`:

```ts
import type { SessionData } from '@/lib/api/types'

declare module 'next-auth' {
  interface Session {
    accessToken: string
    account: SessionData
  }

  interface User {
    accessToken: string
    account: SessionData
  }
}

declare module 'next-auth/jwt' {
  interface JWT {
    accessToken?: string
    account?: SessionData
  }
}
```

`web/src/lib/auth/options.ts`:

```ts
import type { NextAuthOptions } from 'next-auth'
import CredentialsProvider from 'next-auth/providers/credentials'

import { API_URL } from '@/lib/api/client'
import type { SessionData } from '@/lib/api/types'

type LoginBody = { data: SessionData & { token: string } }

function errorCode(body: unknown): string {
  if (typeof body === 'object' && body !== null && 'code' in body && typeof body.code === 'string') return body.code

  return 'UNKNOWN'
}

export const authOptions: NextAuthOptions = {
  session: { strategy: 'jwt', maxAge: 60 * 60 * 8 },
  pages: { signIn: '/login' },
  providers: [
    CredentialsProvider({
      name: 'Gesfar',
      credentials: { email: { type: 'email' }, password: { type: 'password' } },
      async authorize(credentials) {
        let response: Response

        try {
          response = await fetch(`${API_URL}/auth/login`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ email: credentials?.email, password: credentials?.password, device_name: 'web' }),
          })
        } catch {
          throw new Error('NETWORK_ERROR')
        }

        const body: unknown = await response.json().catch(() => null)

        if (!response.ok) throw new Error(errorCode(body))

        const { token, ...account } = (body as LoginBody).data

        return { id: String(account.user.id), email: account.user.email, name: account.user.name, accessToken: token, account }
      },
    }),
  ],
  callbacks: {
    async jwt({ token, user }) {
      if (user) {
        token.accessToken = user.accessToken
        token.account = user.account
      }

      return token
    },
    async session({ session, token }) {
      if (token.accessToken && token.account) {
        session.accessToken = token.accessToken
        session.account = token.account
      }

      return session
    },
  },
  events: {
    async signOut({ token }) {
      if (!token.accessToken) return

      await fetch(`${API_URL}/auth/logout`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token.accessToken}`, Accept: 'application/json' },
      }).catch(() => undefined)
    },
  },
}
```

Nota: la API limita el login por email e IP. Como el login pasa por el servidor de Next, la IP es la del servidor; el límite queda en la práctica por email, lo cual es aceptable. Recuperar contraseña se llama desde el navegador (`publicApi`), así que conserva la IP del usuario.

`web/src/app/api/auth/[...nextauth]/route.ts`:

```ts
import NextAuth from 'next-auth'

import { authOptions } from '@/lib/auth/options'

const handler = NextAuth(authOptions)

export { handler as GET, handler as POST }
```

`web/src/lib/auth/session.ts`:

```ts
import 'server-only'

import { getServerSession, type Session } from 'next-auth'
import { redirect } from 'next/navigation'

import { authOptions } from './options'

export async function getSession(): Promise<Session | null> {
  const session = await getServerSession(authOptions)

  return session?.account ? session : null
}

export async function requireTenantSession(): Promise<Session> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (session.account.user.is_superadmin) redirect('/platform')

  return session
}

export async function requirePlatformSession(): Promise<Session> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (!session.account.user.is_superadmin) redirect('/')

  return session
}

export async function redirectIfAuthenticated(): Promise<void> {
  const session = await getSession()

  if (session) redirect(session.account.user.is_superadmin ? '/platform' : '/')
}
```

(Instalar `server-only` si no viene con Next: `pnpm add server-only`.)

`web/src/lib/auth/usePermissions.ts`:

```ts
'use client'

import { useSession } from 'next-auth/react'
import { useCallback } from 'react'

import { hasAny } from './permissions'

export function usePermissions() {
  const { data } = useSession()
  const permissions = data?.account.permissions ?? []
  const can = useCallback((required?: string | readonly string[]) => hasAny(permissions, required), [permissions])

  return { permissions, can }
}
```

`web/src/lib/api/useApi.ts`:

```ts
'use client'

import type { AxiosInstance } from 'axios'
import { signOut, useSession } from 'next-auth/react'
import { useMemo } from 'react'

import { createApiClient } from './client'

export function useApi(): AxiosInstance {
  const { data } = useSession()
  const token = data?.accessToken

  return useMemo(
    () =>
      createApiClient({
        token,
        onUnauthorized: () => {
          void signOut({ callbackUrl: '/login' })
        },
      }),
    [token]
  )
}
```

- [ ] **Paso 5: Tema y providers**

`web/src/theme/theme.ts`:

```ts
'use client'

import { createTheme } from '@mui/material/styles'
import { esES as coreEsES } from '@mui/material/locale'
import { esES as gridEsES } from '@mui/x-data-grid/locales'

export const theme = createTheme(
  {
    cssVariables: true,
    palette: {
      mode: 'light',
      primary: { main: '#0F766E' },
      secondary: { main: '#1D4ED8' },
      background: { default: '#F6F8F8', paper: '#FFFFFF' },
    },
    shape: { borderRadius: 10 },
    typography: {
      fontFamily: 'var(--font-inter), system-ui, sans-serif',
      h1: { fontSize: '1.75rem', fontWeight: 600 },
      h2: { fontSize: '1.375rem', fontWeight: 600 },
      h3: { fontSize: '1.125rem', fontWeight: 600 },
    },
    components: {
      MuiButton: { defaultProps: { disableElevation: true }, styleOverrides: { root: { textTransform: 'none', fontWeight: 600 } } },
      MuiCard: { defaultProps: { variant: 'outlined' } },
      MuiTextField: { defaultProps: { size: 'small', fullWidth: true } },
    },
  },
  coreEsES,
  gridEsES
)
```

`web/src/app/providers.tsx`:

```tsx
'use client'

import { CssBaseline, ThemeProvider } from '@mui/material'
import { AppRouterCacheProvider } from '@mui/material-nextjs/v15-appRouter'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Session } from 'next-auth'
import { SessionProvider } from 'next-auth/react'
import { SnackbarProvider } from 'notistack'
import { useState, type ReactNode } from 'react'

import { theme } from '@/theme/theme'

export function Providers({ session, children }: { session: Session | null; children: ReactNode }) {
  const [queryClient] = useState(
    () =>
      new QueryClient({
        defaultOptions: {
          queries: { staleTime: 30_000, retry: (count, error) => count < 2 && !(error instanceof Error && error.name === 'ApiError') },
        },
      })
  )

  return (
    <AppRouterCacheProvider>
      <ThemeProvider theme={theme}>
        <CssBaseline />
        <SessionProvider session={session}>
          <QueryClientProvider client={queryClient}>
            <SnackbarProvider maxSnack={3} anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}>
              {children}
            </SnackbarProvider>
          </QueryClientProvider>
        </SessionProvider>
      </ThemeProvider>
    </AppRouterCacheProvider>
  )
}
```

Nota: hay que usar el subpath `vXX-appRouter` más alto que traiga la versión instalada de `@mui/material-nextjs`. Se comprueba con `ls node_modules/@mui/material-nextjs`: si existe `v16-appRouter`, usar ese.

Sustituir `web/src/app/layout.tsx` por:

```tsx
import type { Metadata } from 'next'
import { Inter } from 'next/font/google'
import type { ReactNode } from 'react'

import { es } from '@/i18n/es'
import { getSession } from '@/lib/auth/session'

import { Providers } from './providers'

const inter = Inter({ subsets: ['latin'], variable: '--font-inter' })

export const metadata: Metadata = { title: { default: es.app.name, template: `%s · ${es.app.name}` } }

export default async function RootLayout({ children }: { children: ReactNode }) {
  const session = await getSession()

  return (
    <html lang="es" className={inter.variable}>
      <body>
        <Providers session={session}>{children}</Providers>
      </body>
    </html>
  )
}
```

Borrar `web/src/app/page.tsx` y `web/src/app/globals.css` (los sustituyen los grupos de rutas de las tareas 4 y 5), y quitar su import del layout si quedara.

- [ ] **Paso 6: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 7: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): NextAuth contra la API, sesión tipada, guardas de servidor y providers

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Pantallas de acceso (login, recuperar, crear y restablecer contraseña)

**Archivos:**
- Crear:
  - `web/src/features/auth/schemas.ts`
  - `web/src/features/auth/AuthCard.tsx`, `web/src/features/auth/LoginForm.tsx`, `web/src/features/auth/ForgotPasswordForm.tsx`, `web/src/features/auth/PasswordForm.tsx`
  - `web/src/app/(auth)/layout.tsx`, `web/src/app/(auth)/login/page.tsx`, `web/src/app/(auth)/forgot-password/page.tsx`, `web/src/app/(auth)/reset-password/page.tsx`, `web/src/app/(auth)/set-password/page.tsx`
- Test: `web/src/features/auth/schemas.test.ts`, `web/src/features/auth/PasswordForm.test.tsx`

**Interfaces:**
- Consume: `publicApi`, `ApiError`, `loginErrorMessage`, `redirectIfAuthenticated` y `es`.
- Produce:
  - Rutas `/login`, `/forgot-password`, `/reset-password?token&email` y `/set-password?token&email`.
  - `loginSchema`, `forgotSchema` y `passwordSchema` (Zod).
  - `<PasswordForm type="reset"|"set" token?: string email?: string />`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/auth/schemas.test.ts`:

```ts
import { es } from '@/i18n/es'

import { forgotSchema, loginSchema, passwordSchema } from './schemas'

describe('auth schemas', () => {
  it('login exige email válido y contraseña', () => {
    expect(loginSchema.safeParse({ email: 'a@b.es', password: 'x' }).success).toBe(true)
    expect(loginSchema.safeParse({ email: 'no', password: '' }).success).toBe(false)
  })

  it('forgot recorta espacios del email', () => {
    expect(forgotSchema.parse({ email: '  a@b.es ' }).email).toBe('a@b.es')
  })

  it('password exige 8 caracteres con letras y números y que coincidan', () => {
    expect(passwordSchema.safeParse({ password: 'Clave1234', password_confirmation: 'Clave1234' }).success).toBe(true)

    const weak = passwordSchema.safeParse({ password: 'abcdefgh', password_confirmation: 'abcdefgh' })
    expect(weak.success).toBe(false)
    expect(weak.error?.issues[0]?.message).toBe(es.validation.passwordRules)

    const mismatch = passwordSchema.safeParse({ password: 'Clave1234', password_confirmation: 'Clave12345' })
    expect(mismatch.error?.issues[0]).toMatchObject({ path: ['password_confirmation'], message: es.validation.passwordMismatch })
  })
})
```

`web/src/features/auth/PasswordForm.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { PasswordForm } from './PasswordForm'

const post = vi.fn()

vi.mock('@/lib/api/client', () => ({ publicApi: { post: (...args: unknown[]) => post(...args) } }))

describe('PasswordForm', () => {
  beforeEach(() => post.mockReset())

  it('muestra enlace no válido si faltan token o email', () => {
    render(<PasswordForm type="set" />)

    expect(screen.getByText(es.auth.password.invalidLink)).toBeInTheDocument()
  })

  it('envía la contraseña con el tipo y muestra el éxito', async () => {
    post.mockResolvedValue({ data: { data: { message: 'Contraseña guardada. Ya puedes iniciar sesión.' } } })
    render(<PasswordForm type="set" token="tok" email="ana@farmacia.com" />)

    await userEvent.type(screen.getByLabelText(es.auth.password.password), 'Clave1234')
    await userEvent.type(screen.getByLabelText(es.auth.password.confirmation), 'Clave1234')
    await userEvent.click(screen.getByRole('button', { name: es.auth.password.submit }))

    expect(post).toHaveBeenCalledWith('/auth/reset-password', {
      token: 'tok',
      email: 'ana@farmacia.com',
      password: 'Clave1234',
      password_confirmation: 'Clave1234',
      type: 'set',
    })
    expect(await screen.findByText('Contraseña guardada. Ya puedes iniciar sesión.')).toBeInTheDocument()
  })

  it('muestra el error de token caducado y ofrece pedir otro enlace', async () => {
    post.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { token: ['El enlace no es válido o ha caducado. Solicita uno nuevo.'] })
    )
    render(<PasswordForm type="reset" token="tok" email="ana@farmacia.com" />)

    await userEvent.type(screen.getByLabelText(es.auth.password.password), 'Clave1234')
    await userEvent.type(screen.getByLabelText(es.auth.password.confirmation), 'Clave1234')
    await userEvent.click(screen.getByRole('button', { name: es.auth.password.submit }))

    expect(await screen.findByText('El enlace no es válido o ha caducado. Solicita uno nuevo.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.auth.password.requestNew })).toHaveAttribute('href', '/forgot-password')
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/auth`
Resultado esperado: FAIL con `Failed to resolve import "./schemas"`.

- [ ] **Paso 3: Implementar los esquemas y los componentes**

`web/src/features/auth/schemas.ts`:

```ts
import { z } from 'zod'

import { es } from '@/i18n/es'

const email = z.string().trim().min(1, es.validation.required).email(es.validation.email)

export const loginSchema = z.object({ email, password: z.string().min(1, es.validation.required) })
export type LoginInput = z.infer<typeof loginSchema>

export const forgotSchema = z.object({ email })
export type ForgotInput = z.infer<typeof forgotSchema>

export const passwordSchema = z
  .object({
    password: z
      .string()
      .min(8, es.validation.passwordRules)
      .regex(/[A-Za-z]/, es.validation.passwordRules)
      .regex(/\d/, es.validation.passwordRules),
    password_confirmation: z.string(),
  })
  .refine(values => values.password === values.password_confirmation, {
    path: ['password_confirmation'],
    message: es.validation.passwordMismatch,
  })
export type PasswordInput = z.infer<typeof passwordSchema>
```

`web/src/features/auth/AuthCard.tsx`:

```tsx
import { Box, Card, CardContent, Stack, Typography } from '@mui/material'
import type { ReactNode } from 'react'

import { es } from '@/i18n/es'

export function AuthCard({ title, subtitle, children }: { title: string; subtitle?: string; children: ReactNode }) {
  return (
    <Box sx={{ minHeight: '100vh', display: 'grid', placeItems: 'center', p: 2, bgcolor: 'background.default' }}>
      <Card sx={{ width: '100%', maxWidth: 420 }}>
        <CardContent sx={{ p: 4 }}>
          <Stack spacing={3}>
            <Stack spacing={0.5}>
              <Typography variant="overline" color="primary" fontWeight={700}>
                {es.app.name}
              </Typography>
              <Typography variant="h1">{title}</Typography>
              {subtitle && <Typography color="text.secondary">{subtitle}</Typography>}
            </Stack>
            {children}
          </Stack>
        </CardContent>
      </Card>
    </Box>
  )
}
```

`web/src/features/auth/LoginForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Link as MuiLink, Stack, TextField } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { signIn } from 'next-auth/react'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { loginErrorMessage } from '@/lib/auth/loginErrors'

import { loginSchema, type LoginInput } from './schemas'

export function LoginForm({ callbackUrl }: { callbackUrl?: string }) {
  const router = useRouter()
  const [error, setError] = useState<string | null>(null)
  const { register, handleSubmit, formState } = useForm<LoginInput>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: '', password: '' },
  })

  const onSubmit = handleSubmit(async values => {
    setError(null)
    const result = await signIn('credentials', { ...values, redirect: false })

    if (!result || result.error) {
      setError(loginErrorMessage(result?.error))

      return
    }

    // El layout de destino redirige a /platform si es super-administrador.
    router.replace(callbackUrl?.startsWith('/') ? callbackUrl : '/')
    router.refresh()
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {error && <Alert severity="error">{error}</Alert>}
      <TextField
        label={es.auth.login.email}
        type="email"
        autoComplete="email"
        autoFocus
        {...register('email')}
        error={!!formState.errors.email}
        helperText={formState.errors.email?.message}
      />
      <TextField
        label={es.auth.login.password}
        type="password"
        autoComplete="current-password"
        {...register('password')}
        error={!!formState.errors.password}
        helperText={formState.errors.password?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={formState.isSubmitting}>
        {es.auth.login.submit}
      </Button>
      <MuiLink component={Link} href="/forgot-password" variant="body2" textAlign="center">
        {es.auth.login.forgot}
      </MuiLink>
    </Stack>
  )
}
```

`web/src/features/auth/ForgotPasswordForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Link as MuiLink, Stack, TextField } from '@mui/material'
import Link from 'next/link'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { publicApi } from '@/lib/api/client'
import { toApiError } from '@/lib/api/errors'

import { forgotSchema, type ForgotInput } from './schemas'

export function ForgotPasswordForm() {
  const [result, setResult] = useState<{ ok: boolean; message: string } | null>(null)
  const { register, handleSubmit, formState } = useForm<ForgotInput>({
    resolver: zodResolver(forgotSchema),
    defaultValues: { email: '' },
  })

  const onSubmit = handleSubmit(async values => {
    try {
      const response = await publicApi.post<{ data: { message: string } }>('/auth/forgot-password', values)
      setResult({ ok: true, message: response.data.data.message })
    } catch (error) {
      setResult({ ok: false, message: toApiError(error).message })
    }
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {result && <Alert severity={result.ok ? 'success' : 'error'}>{result.message}</Alert>}
      <TextField
        label={es.auth.login.email}
        type="email"
        autoComplete="email"
        {...register('email')}
        error={!!formState.errors.email}
        helperText={formState.errors.email?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={formState.isSubmitting}>
        {es.auth.forgot.submit}
      </Button>
      <MuiLink component={Link} href="/login" variant="body2" textAlign="center">
        {es.auth.forgot.backToLogin}
      </MuiLink>
    </Stack>
  )
}
```

`web/src/features/auth/PasswordForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Link as MuiLink, Stack, TextField } from '@mui/material'
import Link from 'next/link'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { publicApi } from '@/lib/api/client'
import { toApiError } from '@/lib/api/errors'

import { passwordSchema, type PasswordInput } from './schemas'

type Props = { type: 'reset' | 'set'; token?: string; email?: string }

export function PasswordForm({ type, token, email }: Props) {
  const [done, setDone] = useState<string | null>(null)
  const [linkError, setLinkError] = useState<string | null>(null)
  const { register, handleSubmit, formState, setError } = useForm<PasswordInput>({
    resolver: zodResolver(passwordSchema),
    defaultValues: { password: '', password_confirmation: '' },
  })

  if (!token || !email) {
    return (
      <Stack spacing={2}>
        <Alert severity="warning">{es.auth.password.invalidLink}</Alert>
        <MuiLink component={Link} href="/forgot-password">
          {es.auth.password.requestNew}
        </MuiLink>
      </Stack>
    )
  }

  if (done) {
    return (
      <Stack spacing={2}>
        <Alert severity="success">{done}</Alert>
        <Button component={Link} href="/login" variant="contained">
          {es.auth.password.goToLogin}
        </Button>
      </Stack>
    )
  }

  const onSubmit = handleSubmit(async values => {
    setLinkError(null)

    try {
      const response = await publicApi.post<{ data: { message: string } }>('/auth/reset-password', {
        token,
        email,
        ...values,
        type,
      })
      setDone(response.data.data.message)
    } catch (error) {
      const apiError = toApiError(error)
      const tokenError = apiError.fieldErrors.token?.[0]
      const passwordError = apiError.fieldErrors.password?.[0]

      if (passwordError) setError('password', { type: 'server', message: passwordError })
      setLinkError(tokenError ?? (passwordError ? null : apiError.message))
    }
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {linkError && (
        <Alert
          severity="error"
          action={
            <MuiLink component={Link} href="/forgot-password" color="inherit">
              {es.auth.password.requestNew}
            </MuiLink>
          }
        >
          {linkError}
        </Alert>
      )}
      <TextField
        id="password"
        label={es.auth.password.password}
        type="password"
        autoComplete="new-password"
        {...register('password')}
        error={!!formState.errors.password}
        helperText={formState.errors.password?.message ?? es.validation.passwordRules}
      />
      <TextField
        id="password_confirmation"
        label={es.auth.password.confirmation}
        type="password"
        autoComplete="new-password"
        {...register('password_confirmation')}
        error={!!formState.errors.password_confirmation}
        helperText={formState.errors.password_confirmation?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={formState.isSubmitting}>
        {es.auth.password.submit}
      </Button>
    </Stack>
  )
}
```

- [ ] **Paso 4: Páginas**

`web/src/app/(auth)/layout.tsx`:

```tsx
import type { ReactNode } from 'react'

export default function AuthLayout({ children }: { children: ReactNode }) {
  return children
}
```

`web/src/app/(auth)/login/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { AuthCard } from '@/features/auth/AuthCard'
import { LoginForm } from '@/features/auth/LoginForm'
import { es } from '@/i18n/es'
import { redirectIfAuthenticated } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.auth.login.submit }

export default async function LoginPage({ searchParams }: { searchParams: Promise<{ callbackUrl?: string }> }) {
  await redirectIfAuthenticated()
  const { callbackUrl } = await searchParams

  return (
    <AuthCard title={es.auth.login.title} subtitle={es.auth.login.subtitle}>
      <LoginForm callbackUrl={callbackUrl} />
    </AuthCard>
  )
}
```

`web/src/app/(auth)/forgot-password/page.tsx`:

```tsx
import { AuthCard } from '@/features/auth/AuthCard'
import { ForgotPasswordForm } from '@/features/auth/ForgotPasswordForm'
import { es } from '@/i18n/es'

export default function ForgotPasswordPage() {
  return (
    <AuthCard title={es.auth.forgot.title} subtitle={es.auth.forgot.subtitle}>
      <ForgotPasswordForm />
    </AuthCard>
  )
}
```

`web/src/app/(auth)/reset-password/page.tsx`:

```tsx
import { AuthCard } from '@/features/auth/AuthCard'
import { PasswordForm } from '@/features/auth/PasswordForm'
import { es } from '@/i18n/es'

export default async function ResetPasswordPage({ searchParams }: { searchParams: Promise<{ token?: string; email?: string }> }) {
  const { token, email } = await searchParams

  return (
    <AuthCard title={es.auth.password.resetTitle}>
      <PasswordForm type="reset" token={token} email={email} />
    </AuthCard>
  )
}
```

`web/src/app/(auth)/set-password/page.tsx`:

```tsx
import { AuthCard } from '@/features/auth/AuthCard'
import { PasswordForm } from '@/features/auth/PasswordForm'
import { es } from '@/i18n/es'

export default async function SetPasswordPage({ searchParams }: { searchParams: Promise<{ token?: string; email?: string }> }) {
  const { token, email } = await searchParams

  return (
    <AuthCard title={es.auth.password.setTitle}>
      <PasswordForm type="set" token={token} email={email} />
    </AuthCard>
  )
}
```

- [ ] **Paso 5: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 6: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): login, recuperar contraseña y crear/restablecer contraseña

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Estructura de la app (layouts de cliente y de plataforma, menú por permisos e inicio)

**Archivos:**
- Crear:
  - `web/src/features/navigation/nav.ts`
  - `web/src/components/layout/AppShell.tsx`, `web/src/components/layout/NavList.tsx`, `web/src/components/layout/UserMenu.tsx`
  - `web/src/app/(app)/layout.tsx`, `web/src/app/(app)/page.tsx`
  - `web/src/app/(platform)/platform/layout.tsx`, `web/src/app/(platform)/platform/page.tsx`
- Test: `web/src/features/navigation/nav.test.ts`

**Interfaces:**
- Consume: `requireTenantSession`, `requirePlatformSession`, `hasAny`, `usePermissions` y `es`.
- Produce:
  - `type NavItem = { label: string; href: string; icon: SvgIconComponent; permission?: string | readonly string[] }`.
  - `tenantNav: NavItem[]`, `platformNav: NavItem[]` y `filterNav(items: readonly NavItem[], permissions: readonly string[]): NavItem[]`.
  - `isActive(pathname: string, href: string): boolean`.
  - `<AppShell variant="tenant" | "platform">`. Los hitos 2 a 5 añaden entradas a `tenantNav`.

- [ ] **Paso 1: Escribir la prueba que falla**

`web/src/features/navigation/nav.test.ts`:

```ts
import HomeOutlined from '@mui/icons-material/HomeOutlined'

import { filterNav, isActive, platformNav, type NavItem } from './nav'

const items: NavItem[] = [
  { label: 'Inicio', href: '/', icon: HomeOutlined },
  { label: 'Usuarios', href: '/users', icon: HomeOutlined, permission: 'users.view' },
  { label: 'Centros', href: '/centers', icon: HomeOutlined, permission: ['centers.view', 'centers.view_assigned_only'] },
]

describe('navegación', () => {
  it('filtra por permisos', () => {
    expect(filterNav(items, ['centers.view']).map(i => i.href)).toEqual(['/', '/centers'])
    expect(filterNav(items, []).map(i => i.href)).toEqual(['/'])
  })

  it('marca activa la ruta exacta y sus hijas, pero / solo en exacto', () => {
    expect(isActive('/', '/')).toBe(true)
    expect(isActive('/users', '/')).toBe(false)
    expect(isActive('/users/5', '/users')).toBe(true)
    expect(isActive('/users-invitations', '/users')).toBe(false)
  })

  it('la plataforma tiene clientes y solicitudes de demo', () => {
    expect(platformNav.map(i => i.href)).toEqual(['/platform/tenants', '/platform/demo-requests'])
  })
})
```

- [ ] **Paso 2: Ejecutar la prueba y comprobar que falla**

Ejecutar: `pnpm test src/features/navigation`
Resultado esperado: FAIL con `Failed to resolve import "./nav"`.

- [ ] **Paso 3: Implementar la navegación**

`web/src/features/navigation/nav.ts`:

```ts
import HomeOutlined from '@mui/icons-material/HomeOutlined'
import MarkEmailUnreadOutlined from '@mui/icons-material/MarkEmailUnreadOutlined'
import StorefrontOutlined from '@mui/icons-material/StorefrontOutlined'
import type { SvgIconComponent } from '@mui/icons-material'

import { es } from '@/i18n/es'
import { hasAny } from '@/lib/auth/permissions'

export type NavItem = {
  label: string
  href: string
  icon: SvgIconComponent
  permission?: string | readonly string[]
}

export const tenantNav: NavItem[] = [{ label: es.nav.home, href: '/', icon: HomeOutlined }]

export const platformNav: NavItem[] = [
  { label: es.nav.tenants, href: '/platform/tenants', icon: StorefrontOutlined },
  { label: es.nav.demoRequests, href: '/platform/demo-requests', icon: MarkEmailUnreadOutlined },
]

export function filterNav(items: readonly NavItem[], permissions: readonly string[]): NavItem[] {
  return items.filter(item => hasAny(permissions, item.permission))
}

export function isActive(pathname: string, href: string): boolean {
  if (href === '/') return pathname === '/'

  return pathname === href || pathname.startsWith(`${href}/`)
}
```

- [ ] **Paso 4: Componentes del layout**

`web/src/components/layout/NavList.tsx`:

```tsx
'use client'

import { List, ListItemButton, ListItemIcon, ListItemText } from '@mui/material'
import Link from 'next/link'
import { usePathname } from 'next/navigation'

import { isActive, type NavItem } from '@/features/navigation/nav'

export function NavList({ items, onNavigate }: { items: readonly NavItem[]; onNavigate?: () => void }) {
  const pathname = usePathname()

  return (
    <List component="nav" sx={{ px: 1 }}>
      {items.map(({ href, label, icon: Icon }) => (
        <ListItemButton
          key={href}
          component={Link}
          href={href}
          selected={isActive(pathname, href)}
          onClick={onNavigate}
          sx={{ borderRadius: 2, mb: 0.5 }}
        >
          <ListItemIcon sx={{ minWidth: 36 }}>
            <Icon fontSize="small" />
          </ListItemIcon>
          <ListItemText primary={label} />
        </ListItemButton>
      ))}
    </List>
  )
}
```

`web/src/components/layout/UserMenu.tsx`:

```tsx
'use client'

import LogoutOutlined from '@mui/icons-material/LogoutOutlined'
import { Avatar, Divider, IconButton, ListItemIcon, Menu, MenuItem, Typography } from '@mui/material'
import { signOut, useSession } from 'next-auth/react'
import { useState } from 'react'

import { es } from '@/i18n/es'

export function UserMenu() {
  const { data } = useSession()
  const [anchor, setAnchor] = useState<HTMLElement | null>(null)
  const user = data?.account.user

  if (!user) return null

  return (
    <>
      <IconButton onClick={event => setAnchor(event.currentTarget)} aria-label={user.name}>
        <Avatar sx={{ width: 34, height: 34, bgcolor: 'primary.main' }}>{user.name.charAt(0).toUpperCase()}</Avatar>
      </IconButton>
      <Menu anchorEl={anchor} open={!!anchor} onClose={() => setAnchor(null)}>
        <MenuItem disabled sx={{ opacity: '1 !important', flexDirection: 'column', alignItems: 'flex-start' }}>
          <Typography fontWeight={600}>{[user.name, user.last_name].filter(Boolean).join(' ')}</Typography>
          <Typography variant="body2" color="text.secondary">
            {user.email}
          </Typography>
        </MenuItem>
        <Divider />
        <MenuItem onClick={() => void signOut({ callbackUrl: '/login' })}>
          <ListItemIcon>
            <LogoutOutlined fontSize="small" />
          </ListItemIcon>
          {es.common.logout}
        </MenuItem>
      </Menu>
    </>
  )
}
```

`web/src/components/layout/AppShell.tsx`:

```tsx
'use client'

import MenuOutlined from '@mui/icons-material/MenuOutlined'
import { AppBar, Box, Drawer, IconButton, Toolbar, Typography, useMediaQuery, useTheme } from '@mui/material'
import { useSession } from 'next-auth/react'
import { useState, type ReactNode } from 'react'

import { filterNav, platformNav, tenantNav } from '@/features/navigation/nav'
import { es } from '@/i18n/es'

import { NavList } from './NavList'
import { UserMenu } from './UserMenu'

const DRAWER_WIDTH = 248

export function AppShell({ variant, children }: { variant: 'tenant' | 'platform'; children: ReactNode }) {
  const theme = useTheme()
  const isDesktop = useMediaQuery(theme.breakpoints.up('md'))
  const [mobileOpen, setMobileOpen] = useState(false)
  const { data } = useSession()

  const items = variant === 'platform' ? platformNav : filterNav(tenantNav, data?.account.permissions ?? [])
  const title = variant === 'platform' ? es.app.platformName : (data?.account.tenant?.name ?? es.app.name)

  const drawer = (
    <Box>
      <Toolbar>
        <Typography variant="h3" color="primary">
          {es.app.name}
        </Typography>
      </Toolbar>
      <NavList items={items} onNavigate={() => setMobileOpen(false)} />
    </Box>
  )

  return (
    <Box sx={{ display: 'flex', minHeight: '100vh', bgcolor: 'background.default' }}>
      <AppBar
        position="fixed"
        color="inherit"
        elevation={0}
        sx={{ borderBottom: 1, borderColor: 'divider', ml: { md: `${DRAWER_WIDTH}px` }, width: { md: `calc(100% - ${DRAWER_WIDTH}px)` } }}
      >
        <Toolbar>
          {!isDesktop && (
            <IconButton edge="start" onClick={() => setMobileOpen(true)} sx={{ mr: 1 }} aria-label="menu">
              <MenuOutlined />
            </IconButton>
          )}
          <Typography variant="h3" sx={{ flexGrow: 1 }} noWrap>
            {title}
          </Typography>
          <UserMenu />
        </Toolbar>
      </AppBar>
      <Drawer
        variant={isDesktop ? 'permanent' : 'temporary'}
        open={isDesktop || mobileOpen}
        onClose={() => setMobileOpen(false)}
        sx={{ width: DRAWER_WIDTH, flexShrink: 0, '& .MuiDrawer-paper': { width: DRAWER_WIDTH, boxSizing: 'border-box' } }}
      >
        {drawer}
      </Drawer>
      <Box component="main" sx={{ flexGrow: 1, p: { xs: 2, md: 3 }, mt: 8, minWidth: 0 }}>
        {children}
      </Box>
    </Box>
  )
}
```

- [ ] **Paso 5: Layouts y páginas**

`web/src/app/(app)/layout.tsx`:

```tsx
import type { ReactNode } from 'react'

import { AppShell } from '@/components/layout/AppShell'
import { requireTenantSession } from '@/lib/auth/session'

export default async function TenantLayout({ children }: { children: ReactNode }) {
  await requireTenantSession()

  return <AppShell variant="tenant">{children}</AppShell>
}
```

`web/src/app/(app)/page.tsx`:

```tsx
import StorefrontOutlined from '@mui/icons-material/StorefrontOutlined'
import { Card, CardContent, List, ListItem, ListItemIcon, ListItemText, Stack, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import { requireTenantSession } from '@/lib/auth/session'

export default async function HomePage() {
  const { account } = await requireTenantSession()

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.home.greeting(account.user.name)}</Typography>
      <Card>
        <CardContent>
          <Typography variant="h3" gutterBottom>
            {es.home.pharmacies}
          </Typography>
          {account.pharmacies.length === 0 ? (
            <Typography color="text.secondary">{es.home.noPharmacies}</Typography>
          ) : (
            <List dense>
              {account.pharmacies.map(pharmacy => (
                <ListItem key={pharmacy.id}>
                  <ListItemIcon>
                    <StorefrontOutlined fontSize="small" />
                  </ListItemIcon>
                  <ListItemText primary={pharmacy.name} />
                </ListItem>
              ))}
            </List>
          )}
        </CardContent>
      </Card>
    </Stack>
  )
}
```

`web/src/app/(platform)/platform/layout.tsx`:

```tsx
import type { ReactNode } from 'react'

import { AppShell } from '@/components/layout/AppShell'
import { requirePlatformSession } from '@/lib/auth/session'

export default async function PlatformLayout({ children }: { children: ReactNode }) {
  await requirePlatformSession()

  return <AppShell variant="platform">{children}</AppShell>
}
```

`web/src/app/(platform)/platform/page.tsx`:

```tsx
import { redirect } from 'next/navigation'

export default function PlatformIndex() {
  redirect('/platform/tenants')
}
```

- [ ] **Paso 6: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint && pnpm build`
Resultado esperado: todo en verde. El build compila los grupos de rutas.

- [ ] **Paso 7: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): layouts de cliente y plataforma con menú filtrado por permisos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Plataforma: clientes (listado, alta, ficha y ciclo de vida)

**Archivos:**
- Crear:
  - `web/src/components/feedback/ConfirmDialog.tsx`, `web/src/components/data/StatusChip.tsx`
  - `web/src/features/platform/tenants/schemas.ts`, `web/src/features/platform/tenants/api.ts`
  - `web/src/features/platform/tenants/TenantsTable.tsx`, `web/src/features/platform/tenants/TenantForm.tsx`, `web/src/features/platform/tenants/NewTenantView.tsx`, `web/src/features/platform/tenants/TenantDetail.tsx`
  - `web/src/app/(platform)/platform/tenants/page.tsx`, `web/src/app/(platform)/platform/tenants/new/page.tsx`, `web/src/app/(platform)/platform/tenants/[id]/page.tsx`
- Test: `web/src/features/platform/tenants/schemas.test.ts`

**Interfaces:**
- Consume: `useApi`, `ApiError`, `toApiError`, `applyFieldErrors`, `Tenant`, `DemoRequest`, `Paginated`, `formatDate` y `es`.
- Produce:
  - `tenantCreateSchema`, `TenantCreateInput`, `tenantUpdateSchema`, `TenantUpdateInput`, `TENANT_CREATE_FIELDS` y `TENANT_UPDATE_FIELDS`.
  - `demoToTenantDefaults(demo: DemoRequest): TenantCreateInput` y `emptyTenantCreate: TenantCreateInput`.
  - Hooks:
    - `useTenants(params: TenantListParams)` y `useTenant(id: number)`;
    - `useCreateTenant()`, `useUpdateTenant(id)` y `useTenantAction(id)`, este último con `mutate('suspend'|'reactivate'|'cancel')`.
  - `<ConfirmDialog open title message confirmLabel color? loading? onConfirm onClose />`.
  - `<StatusChip label color />`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/platform/tenants/schemas.test.ts`:

```ts
import type { DemoRequest } from '@/lib/api/types'

import { demoToTenantDefaults, emptyTenantCreate, tenantCreateSchema } from './schemas'

describe('tenantCreateSchema', () => {
  it('acepta el mínimo: nombre, email de contacto, farmacia y titular', () => {
    const input = {
      ...emptyTenantCreate,
      tenant: { ...emptyTenantCreate.tenant, name: 'Farmacia Sol', contact_email: 'sol@f.es' },
      pharmacy: { ...emptyTenantCreate.pharmacy, name: 'Farmacia Sol' },
      owner: { ...emptyTenantCreate.owner, name: 'Ana', email: 'ana@f.es' },
    }

    expect(tenantCreateSchema.safeParse(input).success).toBe(true)
  })

  it('marca los obligatorios con su ruta anidada', () => {
    const result = tenantCreateSchema.safeParse(emptyTenantCreate)
    const paths = result.error?.issues.map(issue => issue.path.join('.'))

    expect(paths).toEqual(expect.arrayContaining(['tenant.name', 'tenant.contact_email', 'pharmacy.name', 'owner.name', 'owner.email']))
  })
})

describe('demoToTenantDefaults', () => {
  it('rellena el alta a partir de la solicitud de demo', () => {
    const demo: DemoRequest = {
      id: 7,
      contact_name: 'Lucía Pérez',
      pharmacy_name: 'Farmacia Pérez',
      email: 'lucia@perez.es',
      phone: '600111222',
      province: 'Valencia',
      num_pharmacies: 2,
      message: null,
      status: 'contacted',
      internal_notes: null,
      tenant_id: null,
      created_at: '2026-10-01T10:00:00Z',
    }

    const defaults = demoToTenantDefaults(demo)

    expect(defaults.tenant).toMatchObject({ name: 'Farmacia Pérez', contact_email: 'lucia@perez.es', contact_phone: '600111222' })
    expect(defaults.pharmacy).toMatchObject({ name: 'Farmacia Pérez', province: 'Valencia', phone: '600111222' })
    expect(defaults.owner).toMatchObject({ name: 'Lucía Pérez', email: 'lucia@perez.es' })
    expect(defaults.demo_request_id).toBe(7)
  })
})
```

- [ ] **Paso 2: Ejecutar la prueba y comprobar que falla**

Ejecutar: `pnpm test src/features/platform/tenants`
Resultado esperado: FAIL con `Failed to resolve import "./schemas"`.

- [ ] **Paso 3: Esquemas**

`web/src/features/platform/tenants/schemas.ts`:

```ts
import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { DemoRequest } from '@/lib/api/types'

const required = (max = 255) => z.string().trim().min(1, es.validation.required).max(max, es.validation.max(max))
const optional = (max = 255) => z.string().trim().max(max, es.validation.max(max))
const email = z.string().trim().min(1, es.validation.required).email(es.validation.email)

export const tenantUpdateSchema = z.object({
  name: required(),
  cif: optional(20),
  contact_email: email,
  contact_phone: optional(30),
  notes: optional(5000),
})
export type TenantUpdateInput = z.infer<typeof tenantUpdateSchema>
export const TENANT_UPDATE_FIELDS = ['name', 'cif', 'contact_email', 'contact_phone', 'notes'] as const satisfies readonly Path<TenantUpdateInput>[]

export const tenantCreateSchema = z.object({
  tenant: tenantUpdateSchema,
  pharmacy: z.object({
    name: required(),
    nif: optional(20),
    address: optional(),
    city: optional(100),
    province: optional(100),
    zip_code: optional(10),
    phone: optional(30),
  }),
  owner: z.object({ name: required(), last_name: optional(), email, phone: optional(30) }),
  demo_request_id: z.number().int().positive().optional(),
})
export type TenantCreateInput = z.infer<typeof tenantCreateSchema>

export const TENANT_CREATE_FIELDS = [
  'tenant.name',
  'tenant.cif',
  'tenant.contact_email',
  'tenant.contact_phone',
  'tenant.notes',
  'pharmacy.name',
  'pharmacy.nif',
  'pharmacy.address',
  'pharmacy.city',
  'pharmacy.province',
  'pharmacy.zip_code',
  'pharmacy.phone',
  'owner.name',
  'owner.last_name',
  'owner.email',
  'owner.phone',
] as const satisfies readonly Path<TenantCreateInput>[]

export const emptyTenantCreate: TenantCreateInput = {
  tenant: { name: '', cif: '', contact_email: '', contact_phone: '', notes: '' },
  pharmacy: { name: '', nif: '', address: '', city: '', province: '', zip_code: '', phone: '' },
  owner: { name: '', last_name: '', email: '', phone: '' },
}

export function demoToTenantDefaults(demo: DemoRequest): TenantCreateInput {
  return {
    tenant: { ...emptyTenantCreate.tenant, name: demo.pharmacy_name, contact_email: demo.email, contact_phone: demo.phone },
    pharmacy: { ...emptyTenantCreate.pharmacy, name: demo.pharmacy_name, province: demo.province ?? '', phone: demo.phone },
    owner: { ...emptyTenantCreate.owner, name: demo.contact_name, email: demo.email, phone: demo.phone },
    demo_request_id: demo.id,
  }
}
```

- [ ] **Paso 4: Hooks de la API**

`web/src/features/platform/tenants/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { Paginated, Tenant, TenantStatus } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import type { TenantCreateInput, TenantUpdateInput } from './schemas'

export type TenantListParams = { page: number; perPage: number; search: string; status: TenantStatus | '' }
export type TenantAction = 'suspend' | 'reactivate' | 'cancel'

export const tenantKeys = {
  all: ['platform', 'tenants'] as const,
  list: (params: TenantListParams) => [...tenantKeys.all, 'list', params] as const,
  detail: (id: number) => [...tenantKeys.all, 'detail', id] as const,
}

export function useTenants(params: TenantListParams) {
  const api = useApi()

  return useQuery({
    queryKey: tenantKeys.list(params),
    queryFn: async () =>
      (
        await api.get<Paginated<Tenant>>('/platform/tenants', {
          params: {
            page: params.page,
            per_page: params.perPage,
            search: params.search || undefined,
            'filter[status]': params.status || undefined,
          },
        })
      ).data,
    placeholderData: keepPreviousData,
  })
}

export function useTenant(id: number) {
  const api = useApi()

  return useQuery({
    queryKey: tenantKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Tenant }>(`/platform/tenants/${id}`)).data.data,
  })
}

export function useCreateTenant() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (input: TenantCreateInput) => (await api.post<{ data: Tenant }>('/platform/tenants', input)).data.data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['platform'] }),
  })
}

export function useUpdateTenant(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (input: TenantUpdateInput) => (await api.patch<{ data: Tenant }>(`/platform/tenants/${id}`, input)).data.data,
    onSuccess: tenant => {
      queryClient.setQueryData(tenantKeys.detail(id), tenant)
      void queryClient.invalidateQueries({ queryKey: tenantKeys.all })
    },
  })
}

export function useTenantAction(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (action: TenantAction) => (await api.post<{ data: Tenant }>(`/platform/tenants/${id}/${action}`)).data.data,
    onSuccess: tenant => {
      queryClient.setQueryData(tenantKeys.detail(id), tenant)
      void queryClient.invalidateQueries({ queryKey: tenantKeys.all })
    },
  })
}
```

- [ ] **Paso 5: Componentes compartidos**

`web/src/components/feedback/ConfirmDialog.tsx`:

```tsx
'use client'

import { Button, Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle } from '@mui/material'

import { es } from '@/i18n/es'

type Props = {
  open: boolean
  title: string
  message: string
  confirmLabel: string
  color?: 'primary' | 'error' | 'warning'
  loading?: boolean
  onConfirm: () => void
  onClose: () => void
}

export function ConfirmDialog({ open, title, message, confirmLabel, color = 'primary', loading, onConfirm, onClose }: Props) {
  return (
    <Dialog open={open} onClose={loading ? undefined : onClose} maxWidth="xs" fullWidth>
      <DialogTitle>{title}</DialogTitle>
      <DialogContent>
        <DialogContentText>{message}</DialogContentText>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button onClick={onConfirm} variant="contained" color={color} disabled={loading}>
          {confirmLabel}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
```

`web/src/components/data/StatusChip.tsx`:

```tsx
import { Chip } from '@mui/material'

export type ChipColor = 'default' | 'success' | 'warning' | 'error' | 'info'

export function StatusChip({ label, color }: { label: string; color: ChipColor }) {
  return <Chip size="small" label={label} color={color} variant={color === 'default' ? 'outlined' : 'filled'} />
}
```

- [ ] **Paso 6: Vistas de clientes**

`web/src/features/platform/tenants/TenantsTable.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, Card, MenuItem, Stack, TextField, Typography } from '@mui/material'
import { DataGrid, type GridColDef, type GridPaginationModel } from '@mui/x-data-grid'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useDeferredValue, useState } from 'react'

import { StatusChip, type ChipColor } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { Tenant, TenantStatus } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { useTenants } from './api'

const t = es.platform.tenants

export const TENANT_STATUS_COLOR: Record<TenantStatus, ChipColor> = { active: 'success', suspended: 'warning', cancelled: 'default' }

const columns: GridColDef<Tenant>[] = [
  { field: 'name', headerName: t.name, flex: 1.5, minWidth: 180 },
  { field: 'cif', headerName: t.cif, width: 120 },
  { field: 'contact_email', headerName: t.contactEmail, flex: 1, minWidth: 180 },
  {
    field: 'status',
    headerName: es.common.status,
    width: 130,
    renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={TENANT_STATUS_COLOR[row.status]} />,
  },
  { field: 'pharmacies_count', headerName: t.pharmacies, width: 100, type: 'number' },
  { field: 'users_count', headerName: t.users, width: 100, type: 'number' },
  { field: 'created_at', headerName: es.common.createdAt, width: 130, valueFormatter: (value: string) => formatDate(value) },
]

export function TenantsTable() {
  const router = useRouter()
  const [pagination, setPagination] = useState<GridPaginationModel>({ page: 0, pageSize: 25 })
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState<TenantStatus | ''>('')
  const deferredSearch = useDeferredValue(search)
  const { data, isFetching } = useTenants({ page: pagination.page + 1, perPage: pagination.pageSize, search: deferredSearch, status })

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        <Button component={Link} href="/platform/tenants/new" variant="contained" startIcon={<AddOutlined />}>
          {t.new}
        </Button>
      </Stack>
      <Card sx={{ p: 2 }}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} mb={2}>
          <TextField label={es.common.search} value={search} onChange={e => setSearch(e.target.value)} sx={{ maxWidth: 360 }} />
          <TextField
            select
            label={es.common.status}
            value={status}
            onChange={e => setStatus(e.target.value as TenantStatus | '')}
            sx={{ maxWidth: 200 }}
          >
            <MenuItem value="">{es.common.all}</MenuItem>
            {(Object.keys(t.status) as TenantStatus[]).map(key => (
              <MenuItem key={key} value={key}>
                {t.status[key]}
              </MenuItem>
            ))}
          </TextField>
        </Stack>
        <DataGrid
          autoHeight
          rows={data?.data ?? []}
          columns={columns}
          loading={isFetching}
          rowCount={data?.meta.total ?? 0}
          paginationMode="server"
          paginationModel={pagination}
          onPaginationModelChange={setPagination}
          pageSizeOptions={[10, 25, 50, 100]}
          disableColumnFilter
          disableRowSelectionOnClick
          onRowClick={({ row }) => router.push(`/platform/tenants/${row.id}`)}
          sx={{ border: 0, '& .MuiDataGrid-row': { cursor: 'pointer' } }}
        />
      </Card>
    </Stack>
  )
}
```

`web/src/features/platform/tenants/TenantForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Card, CardContent, Grid, Stack, TextField, Typography } from '@mui/material'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useForm, type Path } from 'react-hook-form'

import { es } from '@/i18n/es'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import { toApiError } from '@/lib/api/errors'

import { useCreateTenant } from './api'
import { TENANT_CREATE_FIELDS, tenantCreateSchema, type TenantCreateInput } from './schemas'

const t = es.platform.tenants

type FieldDef = { name: Path<TenantCreateInput>; label: string; md?: number; multiline?: boolean; helper?: string; type?: string }

const sections: { title: string; fields: FieldDef[] }[] = [
  {
    title: t.sectionTenant,
    fields: [
      { name: 'tenant.name', label: t.name, md: 6 },
      { name: 'tenant.cif', label: t.cif, md: 6 },
      { name: 'tenant.contact_email', label: t.contactEmail, md: 6, type: 'email' },
      { name: 'tenant.contact_phone', label: t.contactPhone, md: 6 },
      { name: 'tenant.notes', label: t.notes, md: 12, multiline: true },
    ],
  },
  {
    title: t.sectionPharmacy,
    fields: [
      { name: 'pharmacy.name', label: t.pharmacyName, md: 6 },
      { name: 'pharmacy.nif', label: t.nif, md: 6 },
      { name: 'pharmacy.address', label: t.address, md: 12 },
      { name: 'pharmacy.city', label: t.city, md: 4 },
      { name: 'pharmacy.province', label: t.province, md: 4 },
      { name: 'pharmacy.zip_code', label: t.zipCode, md: 4 },
      { name: 'pharmacy.phone', label: t.phone, md: 6 },
    ],
  },
  {
    title: t.sectionOwner,
    fields: [
      { name: 'owner.name', label: t.ownerName, md: 6 },
      { name: 'owner.last_name', label: t.ownerLastName, md: 6 },
      { name: 'owner.email', label: t.ownerEmail, md: 6, type: 'email', helper: t.ownerHelp },
      { name: 'owner.phone', label: t.phone, md: 6 },
    ],
  },
]

function errorAt(errors: object, path: string): string | undefined {
  const value = path.split('.').reduce<unknown>((acc, key) => (acc && typeof acc === 'object' ? (acc as Record<string, unknown>)[key] : undefined), errors)

  return value && typeof value === 'object' && 'message' in value && typeof value.message === 'string' ? value.message : undefined
}

export function TenantForm({ defaultValues, demoLabel }: { defaultValues: TenantCreateInput; demoLabel?: string }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const createTenant = useCreateTenant()
  const { register, handleSubmit, formState, setError } = useForm<TenantCreateInput>({
    resolver: zodResolver(tenantCreateSchema),
    defaultValues,
  })

  const onSubmit = handleSubmit(async values => {
    try {
      const tenant = await createTenant.mutateAsync(values)
      enqueueSnackbar(t.created, { variant: 'success' })
      router.push(`/platform/tenants/${tenant.id}`)
    } catch (error) {
      const apiError = toApiError(error)
      if (!applyFieldErrors(apiError, setError, TENANT_CREATE_FIELDS)) enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      {demoLabel && <Alert severity="info">{demoLabel}</Alert>}
      {sections.map(section => (
        <Card key={section.title}>
          <CardContent>
            <Typography variant="h3" mb={2}>
              {section.title}
            </Typography>
            <Grid container spacing={2}>
              {section.fields.map(field => {
                const message = errorAt(formState.errors, field.name)

                return (
                  <Grid key={field.name} size={{ xs: 12, md: field.md ?? 6 }}>
                    <TextField
                      label={field.label}
                      type={field.type}
                      multiline={field.multiline}
                      minRows={field.multiline ? 3 : undefined}
                      {...register(field.name)}
                      error={!!message}
                      helperText={message ?? field.helper}
                    />
                  </Grid>
                )
              })}
            </Grid>
          </CardContent>
        </Card>
      ))}
      <Stack direction="row" justifyContent="flex-end" spacing={2}>
        <Button onClick={() => router.back()}>{es.common.cancel}</Button>
        <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
          {t.create}
        </Button>
      </Stack>
    </Stack>
  )
}
```

`web/src/features/platform/tenants/NewTenantView.tsx`:

```tsx
'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'
import { useQuery } from '@tanstack/react-query'

import { es } from '@/i18n/es'
import type { DemoRequest } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import { demoToTenantDefaults, emptyTenantCreate } from './schemas'
import { TenantForm } from './TenantForm'

export function NewTenantView({ demoId }: { demoId?: number }) {
  const api = useApi()
  const demo = useQuery({
    queryKey: ['platform', 'demo-requests', 'detail', demoId],
    queryFn: async () => (await api.get<{ data: DemoRequest }>(`/platform/demo-requests/${demoId}`)).data.data,
    enabled: demoId !== undefined,
  })

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.platform.tenants.new}</Typography>
      {demoId !== undefined && demo.isPending ? (
        <CircularProgress />
      ) : (
        <TenantForm
          defaultValues={demo.data ? demoToTenantDefaults(demo.data) : emptyTenantCreate}
          demoLabel={demo.data ? es.platform.tenants.fromDemo(demo.data.pharmacy_name) : undefined}
        />
      )}
    </Stack>
  )
}
```

`web/src/features/platform/tenants/TenantDetail.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Card, CardContent, CircularProgress, Grid, Stack, TextField, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import { toApiError } from '@/lib/api/errors'
import type { Tenant } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { useTenant, useTenantAction, useUpdateTenant, type TenantAction } from './api'
import { TENANT_UPDATE_FIELDS, tenantUpdateSchema, type TenantUpdateInput } from './schemas'
import { TENANT_STATUS_COLOR } from './TenantsTable'

const t = es.platform.tenants

const ACTIONS: Record<TenantAction, { label: string; confirm: string; color: 'primary' | 'error' | 'warning'; allowedFrom: Tenant['status'][] }> = {
  suspend: { label: t.actions.suspend, confirm: t.actions.suspendConfirm, color: 'warning', allowedFrom: ['active'] },
  reactivate: { label: t.actions.reactivate, confirm: t.actions.reactivateConfirm, color: 'primary', allowedFrom: ['suspended', 'cancelled'] },
  cancel: { label: t.actions.cancel, confirm: t.actions.cancelConfirm, color: 'error', allowedFrom: ['active', 'suspended'] },
}

function toForm(tenant: Tenant): TenantUpdateInput {
  return {
    name: tenant.name,
    cif: tenant.cif ?? '',
    contact_email: tenant.contact_email,
    contact_phone: tenant.contact_phone ?? '',
    notes: tenant.notes ?? '',
  }
}

export function TenantDetail({ id }: { id: number }) {
  const { enqueueSnackbar } = useSnackbar()
  const { data: tenant, isPending, error } = useTenant(id)
  const update = useUpdateTenant(id)
  const action = useTenantAction(id)
  const [pending, setPending] = useState<TenantAction | null>(null)
  const { register, handleSubmit, formState, setError, reset } = useForm<TenantUpdateInput>({ resolver: zodResolver(tenantUpdateSchema) })

  useEffect(() => {
    if (tenant) reset(toForm(tenant))
  }, [tenant, reset])

  if (isPending) return <CircularProgress />
  if (error || !tenant) return <Alert severity="error">{toApiError(error).message}</Alert>

  const onSubmit = handleSubmit(async values => {
    try {
      await update.mutateAsync(values)
      enqueueSnackbar(t.updated, { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)
      if (!applyFieldErrors(apiError, setError, TENANT_UPDATE_FIELDS)) enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  const runAction = async () => {
    if (!pending) return

    try {
      await action.mutateAsync(pending)
      enqueueSnackbar(t.actions.done, { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      setPending(null)
    }
  }

  const fields: { name: keyof TenantUpdateInput; label: string; md: number; multiline?: boolean }[] = [
    { name: 'name', label: t.name, md: 6 },
    { name: 'cif', label: t.cif, md: 6 },
    { name: 'contact_email', label: t.contactEmail, md: 6 },
    { name: 'contact_phone', label: t.contactPhone, md: 6 },
    { name: 'notes', label: t.notes, md: 12, multiline: true },
  ]

  return (
    <Stack spacing={3}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={2}>
        <Stack direction="row" spacing={2} alignItems="center">
          <Typography variant="h1">{tenant.name}</Typography>
          <StatusChip label={t.status[tenant.status]} color={TENANT_STATUS_COLOR[tenant.status]} />
        </Stack>
        <Stack direction="row" spacing={1}>
          {(Object.keys(ACTIONS) as TenantAction[])
            .filter(key => ACTIONS[key].allowedFrom.includes(tenant.status))
            .map(key => (
              <Button key={key} variant="outlined" color={ACTIONS[key].color} onClick={() => setPending(key)}>
                {ACTIONS[key].label}
              </Button>
            ))}
        </Stack>
      </Stack>
      <Typography color="text.secondary">
        {es.common.createdAt}: {formatDate(tenant.created_at)} · {t.pharmacies}: {tenant.pharmacies_count} · {t.users}: {tenant.users_count}
      </Typography>
      <Card component="form" onSubmit={onSubmit} noValidate>
        <CardContent>
          <Grid container spacing={2}>
            {fields.map(field => (
              <Grid key={field.name} size={{ xs: 12, md: field.md }}>
                <TextField
                  label={field.label}
                  multiline={field.multiline}
                  minRows={field.multiline ? 3 : undefined}
                  {...register(field.name)}
                  error={!!formState.errors[field.name]}
                  helperText={formState.errors[field.name]?.message}
                />
              </Grid>
            ))}
          </Grid>
          <Stack direction="row" justifyContent="flex-end" mt={2}>
            <Button type="submit" variant="contained" disabled={formState.isSubmitting || !formState.isDirty}>
              {es.common.save}
            </Button>
          </Stack>
        </CardContent>
      </Card>
      <ConfirmDialog
        open={pending !== null}
        title={pending ? ACTIONS[pending].label : ''}
        message={pending ? ACTIONS[pending].confirm : ''}
        confirmLabel={pending ? ACTIONS[pending].label : es.common.confirm}
        color={pending ? ACTIONS[pending].color : 'primary'}
        loading={action.isPending}
        onConfirm={() => void runAction()}
        onClose={() => setPending(null)}
      />
    </Stack>
  )
}
```

- [ ] **Paso 7: Páginas**

`web/src/app/(platform)/platform/tenants/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { TenantsTable } from '@/features/platform/tenants/TenantsTable'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.platform.tenants.title }

export default function TenantsPage() {
  return <TenantsTable />
}
```

`web/src/app/(platform)/platform/tenants/new/page.tsx`:

```tsx
import { NewTenantView } from '@/features/platform/tenants/NewTenantView'

export default async function NewTenantPage({ searchParams }: { searchParams: Promise<{ demo?: string }> }) {
  const { demo } = await searchParams
  const demoId = demo && /^\d+$/.test(demo) ? Number(demo) : undefined

  return <NewTenantView demoId={demoId} />
}
```

`web/src/app/(platform)/platform/tenants/[id]/page.tsx`:

```tsx
import { notFound } from 'next/navigation'

import { TenantDetail } from '@/features/platform/tenants/TenantDetail'

export default async function TenantPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params

  if (!/^\d+$/.test(id)) notFound()

  return <TenantDetail id={Number(id)} />
}
```

- [ ] **Paso 8: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint && pnpm build`
Resultado esperado: todo en verde.

- [ ] **Paso 9: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): plataforma de clientes con listado, alta, ficha y suspensión

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Plataforma: solicitudes de demo

**Archivos:**
- Crear:
  - `web/src/features/platform/demo-requests/schemas.ts`, `web/src/features/platform/demo-requests/api.ts`
  - `web/src/features/platform/demo-requests/DemoRequestsTable.tsx`, `web/src/features/platform/demo-requests/DemoRequestDrawer.tsx`
  - `web/src/app/(platform)/platform/demo-requests/page.tsx`
- Test: `web/src/features/platform/demo-requests/schemas.test.ts`

**Interfaces:**
- Consume: `useApi`, `Paginated`, `DemoRequest`, `StatusChip`, `formatDateTime`, `toApiError` y `es`.
- Produce:
  - `demoRequestUpdateSchema` y `DemoRequestUpdateInput`, con `{status: 'new'|'contacted'|'discarded', internal_notes: string}`.
  - `EDITABLE_DEMO_STATUSES`.
  - `useDemoRequests(params)` y `useUpdateDemoRequest(id)`.

- [ ] **Paso 1: Escribir la prueba que falla**

`web/src/features/platform/demo-requests/schemas.test.ts`:

```ts
import { demoRequestUpdateSchema, EDITABLE_DEMO_STATUSES } from './schemas'

describe('demoRequestUpdateSchema', () => {
  it('solo permite estados editables a mano', () => {
    expect(EDITABLE_DEMO_STATUSES).toEqual(['new', 'contacted', 'discarded'])
    expect(demoRequestUpdateSchema.safeParse({ status: 'contacted', internal_notes: '' }).success).toBe(true)
    expect(demoRequestUpdateSchema.safeParse({ status: 'converted', internal_notes: '' }).success).toBe(false)
  })

  it('limita las notas a 5000 caracteres', () => {
    expect(demoRequestUpdateSchema.safeParse({ status: 'new', internal_notes: 'x'.repeat(5001) }).success).toBe(false)
  })
})
```

- [ ] **Paso 2: Ejecutar la prueba y comprobar que falla**

Ejecutar: `pnpm test src/features/platform/demo-requests`
Resultado esperado: FAIL con `Failed to resolve import "./schemas"`.

- [ ] **Paso 3: Implementar**

`web/src/features/platform/demo-requests/schemas.ts`:

```ts
import { z } from 'zod'

import { es } from '@/i18n/es'

export const EDITABLE_DEMO_STATUSES = ['new', 'contacted', 'discarded'] as const

export const demoRequestUpdateSchema = z.object({
  status: z.enum(EDITABLE_DEMO_STATUSES),
  internal_notes: z.string().max(5000, es.validation.max(5000)),
})
export type DemoRequestUpdateInput = z.infer<typeof demoRequestUpdateSchema>
```

`web/src/features/platform/demo-requests/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { DemoRequest, DemoRequestStatus, Paginated } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import type { DemoRequestUpdateInput } from './schemas'

export type DemoRequestListParams = { page: number; perPage: number; search: string; status: DemoRequestStatus | '' }

const keys = {
  all: ['platform', 'demo-requests'] as const,
  list: (params: DemoRequestListParams) => [...keys.all, 'list', params] as const,
}

export function useDemoRequests(params: DemoRequestListParams) {
  const api = useApi()

  return useQuery({
    queryKey: keys.list(params),
    queryFn: async () =>
      (
        await api.get<Paginated<DemoRequest>>('/platform/demo-requests', {
          params: {
            page: params.page,
            per_page: params.perPage,
            search: params.search || undefined,
            'filter[status]': params.status || undefined,
          },
        })
      ).data,
    placeholderData: keepPreviousData,
  })
}

export function useUpdateDemoRequest(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (input: Partial<DemoRequestUpdateInput>) =>
      (await api.patch<{ data: DemoRequest }>(`/platform/demo-requests/${id}`, input)).data.data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: keys.all }),
  })
}
```

`web/src/features/platform/demo-requests/DemoRequestDrawer.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Divider, Drawer, MenuItem, Stack, TextField, Typography } from '@mui/material'
import Link from 'next/link'
import { useSnackbar } from 'notistack'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { DemoRequest } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useUpdateDemoRequest } from './api'
import { demoRequestUpdateSchema, EDITABLE_DEMO_STATUSES, type DemoRequestUpdateInput } from './schemas'

const t = es.platform.demoRequests

function Row({ label, value }: { label: string; value: string | number | null }) {
  return (
    <Stack>
      <Typography variant="caption" color="text.secondary">
        {label}
      </Typography>
      <Typography sx={{ whiteSpace: 'pre-wrap' }}>{value ?? es.common.empty}</Typography>
    </Stack>
  )
}

export function DemoRequestDrawer({ demo, onClose }: { demo: DemoRequest; onClose: () => void }) {
  const { enqueueSnackbar } = useSnackbar()
  const update = useUpdateDemoRequest(demo.id)
  const converted = demo.status === 'converted'
  const { register, handleSubmit, formState } = useForm<DemoRequestUpdateInput>({
    resolver: zodResolver(demoRequestUpdateSchema),
    // Una solicitud convertida no puede cambiar de estado (la API responde INVALID_TRANSITION); solo se editan las notas.
    defaultValues: { status: demo.status === 'converted' ? 'contacted' : demo.status, internal_notes: demo.internal_notes ?? '' },
  })

  const onSubmit = handleSubmit(async values => {
    try {
      await update.mutateAsync(converted ? { internal_notes: values.internal_notes } : values)
      enqueueSnackbar(t.updated, { variant: 'success' })
      onClose()
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  })

  return (
    <Drawer anchor="right" open onClose={onClose} PaperProps={{ sx: { width: { xs: '100%', sm: 440 } } }}>
      <Stack component="form" onSubmit={onSubmit} spacing={2} p={3} noValidate>
        <Typography variant="h2">{demo.pharmacy_name}</Typography>
        <Typography variant="body2" color="text.secondary">
          {formatDateTime(demo.created_at)}
        </Typography>
        <Row label={t.contactName} value={demo.contact_name} />
        <Row label={t.email} value={demo.email} />
        <Row label={t.phone} value={demo.phone} />
        <Row label={t.province} value={demo.province} />
        <Row label={t.numPharmacies} value={demo.num_pharmacies} />
        <Row label={t.message} value={demo.message} />
        <Divider />
        {converted ? (
          <Typography color="success.main">{t.status.converted}</Typography>
        ) : (
          <TextField select label={es.common.status} {...register('status')}>
            {EDITABLE_DEMO_STATUSES.map(status => (
              <MenuItem key={status} value={status}>
                {t.status[status]}
              </MenuItem>
            ))}
          </TextField>
        )}
        <TextField
          label={t.internalNotes}
          multiline
          minRows={3}
          {...register('internal_notes')}
          error={!!formState.errors.internal_notes}
          helperText={formState.errors.internal_notes?.message}
        />
        <Stack direction="row" spacing={1} justifyContent="space-between">
          <Button component={Link} href={`/platform/tenants/new?demo=${demo.id}`} disabled={converted}>
            {t.convert}
          </Button>
          <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
            {es.common.save}
          </Button>
        </Stack>
      </Stack>
    </Drawer>
  )
}
```

`web/src/features/platform/demo-requests/DemoRequestsTable.tsx`:

```tsx
'use client'

import { Card, MenuItem, Stack, TextField, Typography } from '@mui/material'
import { DataGrid, type GridColDef, type GridPaginationModel } from '@mui/x-data-grid'
import { useDeferredValue, useState } from 'react'

import { StatusChip, type ChipColor } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { DemoRequest, DemoRequestStatus } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useDemoRequests } from './api'
import { DemoRequestDrawer } from './DemoRequestDrawer'

const t = es.platform.demoRequests

const STATUS_COLOR: Record<DemoRequestStatus, ChipColor> = { new: 'info', contacted: 'warning', converted: 'success', discarded: 'default' }

const columns: GridColDef<DemoRequest>[] = [
  { field: 'created_at', headerName: es.common.createdAt, width: 160, valueFormatter: (value: string) => formatDateTime(value) },
  { field: 'pharmacy_name', headerName: t.pharmacyName, flex: 1, minWidth: 160 },
  { field: 'contact_name', headerName: t.contactName, flex: 1, minWidth: 140 },
  { field: 'email', headerName: t.email, flex: 1, minWidth: 180 },
  { field: 'phone', headerName: t.phone, width: 130 },
  { field: 'province', headerName: t.province, width: 130 },
  {
    field: 'status',
    headerName: es.common.status,
    width: 130,
    renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={STATUS_COLOR[row.status]} />,
  },
]

export function DemoRequestsTable() {
  const [pagination, setPagination] = useState<GridPaginationModel>({ page: 0, pageSize: 25 })
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState<DemoRequestStatus | ''>('')
  const [selected, setSelected] = useState<DemoRequest | null>(null)
  const deferredSearch = useDeferredValue(search)
  const { data, isFetching } = useDemoRequests({ page: pagination.page + 1, perPage: pagination.pageSize, search: deferredSearch, status })

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <Card sx={{ p: 2 }}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} mb={2}>
          <TextField label={es.common.search} value={search} onChange={e => setSearch(e.target.value)} sx={{ maxWidth: 360 }} />
          <TextField
            select
            label={es.common.status}
            value={status}
            onChange={e => setStatus(e.target.value as DemoRequestStatus | '')}
            sx={{ maxWidth: 200 }}
          >
            <MenuItem value="">{es.common.all}</MenuItem>
            {(Object.keys(t.status) as DemoRequestStatus[]).map(key => (
              <MenuItem key={key} value={key}>
                {t.status[key]}
              </MenuItem>
            ))}
          </TextField>
        </Stack>
        <DataGrid
          autoHeight
          rows={data?.data ?? []}
          columns={columns}
          loading={isFetching}
          rowCount={data?.meta.total ?? 0}
          paginationMode="server"
          paginationModel={pagination}
          onPaginationModelChange={setPagination}
          pageSizeOptions={[10, 25, 50, 100]}
          disableColumnFilter
          disableRowSelectionOnClick
          onRowClick={({ row }) => setSelected(row)}
          sx={{ border: 0, '& .MuiDataGrid-row': { cursor: 'pointer' } }}
        />
      </Card>
      {selected && <DemoRequestDrawer key={selected.id} demo={selected} onClose={() => setSelected(null)} />}
    </Stack>
  )
}
```

`web/src/app/(platform)/platform/demo-requests/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { DemoRequestsTable } from '@/features/platform/demo-requests/DemoRequestsTable'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.platform.demoRequests.title }

export default function DemoRequestsPage() {
  return <DemoRequestsTable />
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint && pnpm build`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): solicitudes de demo con gestión de estado y conversión en cliente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Cabeceras de seguridad, documentación y verificación de extremo a extremo

**Archivos:**
- Modificar: `web/next.config.ts`, `CLAUDE.md` (raíz del repositorio; sección web)
- Test: verificación manual contra la API real, documentada abajo

**Interfaces:**
- Consume: la API del hito 1A en marcha (`php artisan serve`).

- [ ] **Paso 1: Cabeceras de seguridad**

Sustituir `web/next.config.ts` por:

```ts
import type { NextConfig } from 'next'

const securityHeaders = [
  { key: 'X-Frame-Options', value: 'DENY' },
  { key: 'X-Content-Type-Options', value: 'nosniff' },
  { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
  { key: 'Permissions-Policy', value: 'camera=(), microphone=(), geolocation=()' },
  { key: 'Strict-Transport-Security', value: 'max-age=63072000; includeSubDomains; preload' },
]

const nextConfig: NextConfig = {
  poweredByHeader: false,
  async headers() {
    return [{ source: '/:path*', headers: securityHeaders }]
  },
}

export default nextConfig
```

(La CSP completa se añade en el hito 6, junto con el despliegue, cuando se conozcan los dominios definitivos.)

- [ ] **Paso 2: Sección web del CLAUDE.md**

Añadir al final de `CLAUDE.md`:

````markdown
## Comandos (web/)

```bash
pnpm dev                 # http://localhost:3000 (necesita la API en :8000)
pnpm test                # Vitest
pnpm test src/lib/api    # una carpeta o archivo
pnpm lint && pnpm typecheck && pnpm build
```

## Reglas de la web

- Grupos de rutas: `(auth)` (login, contraseñas), `(app)` (cliente, protegido por `requireTenantSession` en su layout) y `(platform)/platform` (Super-administrador, `requirePlatformSession`). La protección se hace en los layouts de servidor, no en middleware/proxy.
- Datos: TanStack Query con `useApi()` (Axios con el token de Sanctum de la sesión). Las claves de query se agrupan por feature (`tenantKeys`). Sin Redux.
- Errores: todo rechazo es `ApiError`. Los 422 se pintan con `applyFieldErrors(error, setError, FIELDS)`; si no corresponden a ningún campo, se muestran como aviso con notistack.
- Sesión: `session.accessToken` y `session.account` (user, tenant, roles, permissions, pharmacies). Si cambia la respuesta de `/auth/login` en la API, actualizar `src/lib/api/types.ts` (`SessionData`) y `src/lib/auth/options.ts`.
- Menú: `src/features/navigation/nav.ts`. Cada módulo nuevo añade su entrada a `tenantNav` con `permission`.
- Textos: siempre en `src/i18n/es.ts`.
- Organización por feature: `src/features/<feature>/{schemas,api,Componentes}.ts(x)` y páginas finas en `src/app`.
````

- [ ] **Paso 3: Verificación de extremo a extremo**

En tres terminales:

```bash
# 1. API
cd /Users/pomo/Documents/App/farmacias/api
php artisan migrate:fresh --seed
php artisan gesfar:create-superadmin --email=admin@gesfar.test --name=Admin --password=ClaveSegura123
php artisan serve
# 2. Web
cd /Users/pomo/Documents/App/farmacias/web && pnpm dev
```

Comprobar en http://localhost:3000, y anotar el resultado de cada punto:
1. Ir a `/` sin sesión redirige a `/login`.
2. Entrar como `admin@gesfar.test` lleva a `/platform/tenants`.
3. Enviar una solicitud de demo con curl:
   ```bash
   curl -X POST localhost:8000/api/public/demo-requests -H 'Accept: application/json' -H 'Content-Type: application/json' \
     -d '{"contact_name":"Lucía","pharmacy_name":"Farmacia Prueba","email":"lucia@prueba.test","phone":"600000000","privacy_accepted":true}'
   ```
   Aparece en `/platform/demo-requests`; se puede cambiar a "Contactada" y guardar.
4. "Convertir en cliente" abre el alta con los datos rellenos. Al dar de alta lleva a la ficha, y la solicitud aparece como "Convertida".
5. En `storage/logs/laravel.log` aparece el email "Crea tu contraseña". Abrir el enlace, crear la contraseña y entrar como titular: se ve "Hola, Lucía" y su farmacia.
6. Como titular, ir a `/platform` redirige a `/`.
7. Desde el super-administrador (otra ventana o navegador), suspender el cliente. La siguiente navegación del titular que llame a la API cierra su sesión. Intentar entrar de nuevo muestra "La cuenta de tu farmacia no está activa".
8. Con la API parada, intentar entrar muestra un error de conexión entendible, no una pantalla rota.

Si un punto falla, se corrige antes del commit siguiendo superpowers:systematic-debugging.

- [ ] **Paso 4: Comprobaciones finales y commit**

```bash
cd /Users/pomo/Documents/App/farmacias/web && pnpm lint && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web CLAUDE.md
git commit -m "chore(web): cabeceras de seguridad, guía en CLAUDE.md y verificación e2e del hito 1

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```
