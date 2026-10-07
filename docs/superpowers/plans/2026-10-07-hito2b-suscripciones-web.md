# Hito 2B: Plan de implementación de suscripciones en la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que la web de Gesfar ofrezca:
- un alta autónoma con calculadora de precio;
- un aviso de prueba o de impago;
- una pantalla de bloqueo cuando la cuenta caduca;
- la página "Mi suscripción", con Checkout, cambio de plan y portal;
- la gestión de facturación del Super-administrador;
- una sesión que se refresca sola, para que el estado de cobro y los permisos no queden desfasados.

**Arquitectura:**
- La sesión de NextAuth incorpora `account.billing`. El callback `jwt` la refresca contra `/auth/me` cada 5 minutos y cuando se llama a `update()` desde el cliente.
- El layout `(app)` se divide en dos grupos:
  - `(app)/(main)` agrupa las páginas que se bloquean si la cuenta caduca;
  - `(app)/suscripcion` queda siempre accesible.
- El precio se calcula en vivo con una copia exacta del `PlanCalculator` de la API, usando los precios de `GET /public/pricing`.

**Stack técnico:** Next.js 16, React 19, MUI 7, TanStack Query, NextAuth 4, React Hook Form, Zod 4 y Vitest.

**Especificación:** `docs/superpowers/specs/2026-10-07-gesfar-hito2-suscripciones-design.md` (§4, §5, §6.1–6.3 y §7). La API correspondiente es `docs/superpowers/plans/2026-10-07-hito2a-suscripciones-api.md` y debe estar terminada antes de la tarea 7.

## Restricciones globales

- Se mantienen las reglas de CLAUDE.md para la web:
  - TS estricto, sin `any` ni `@ts-ignore`;
  - todos los textos en `src/i18n/es.ts`;
  - TanStack Query con `useApi()` y claves de query por feature;
  - patrón de listados con `toSortParam`, filas accesibles, `Alert` con "Reintentar" y vuelta a la página 0 al filtrar;
  - formularios con RHF y Zod, `Controller` para los `select` de MUI;
  - `pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build` en verde.
- Contrato de la API (hito 2A):
  - `GET /public/pricing` → `{data:{currency, tax_percent, unit_amounts:{pharmacies,centers,users}, limits:{pharmacies:{min,max},…}}}`.
  - `POST /public/signup`.
  - `GET /billing`, `POST /billing/checkout`, `PUT /billing/plan` y `POST /billing/portal`.
  - Error 402 `SUBSCRIPTION_REQUIRED`, y 422 `PLAN_LIMIT_REACHED` y `PLAN_BELOW_USAGE`.
  - La sesión trae `billing: {status, trial_ends_at, purge_scheduled_at, limits} | null`.
  - Plataforma: `filter[billing_status]` y `…/billing/{extend-trial|complimentary|restart-trial|limits|postpone-purge|purge}`.
- Los importes llegan en **céntimos**. Se muestran con `formatMoney(cents, currency)` en `es-ES`, por ejemplo `236,68 €`.
- `billing.manage` es el permiso que muestra "Mi suscripción".
- Commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Todos los comandos desde `web/`.

## Puntos de atención en la revisión

1. **El precio de Stripe no está disponible** (`/public/pricing` responde 503). La calculadora muestra el aviso de la API y deja continuar el registro sin precio; nunca se rompe la página. Lo prueba la tarea 2.
2. **Volver de Checkout antes de que llegue el webhook.** "Mi suscripción" muestra "Estamos confirmando tu pago…" y vuelve a consultar hasta ver `active`, con un máximo de 60 segundos. Después muestra un mensaje de "puede tardar unos minutos". Lo prueba la tarea 4.
3. **Un usuario que no es Titular en una cuenta bloqueada.** Ve la pantalla de bloqueo con "Avisa al titular" y ningún botón de pago. Lo prueba la tarea 5.
4. **El último día de prueba.** El aviso dice "Tu prueba termina hoy", no "Te quedan 0 días". Lo prueba la tarea 5.
5. **Sesión caducada en el servidor mientras la pestaña sigue abierta.** El refresco de `/auth/me` responde 401: la sesión se anula y se vuelve al login, sin pantallas con datos antiguos. Lo prueba la tarea 1.

---

### Tarea 1: Tipos, sesión refrescada contra `/auth/me` y gestión del 402

**Archivos:**
- Crear: `web/src/lib/auth/refreshAccount.ts`, `web/src/lib/format/money.ts` (o añadir a `lib/format.ts`)
- Modificar:
  - `web/src/lib/api/types.ts`, `web/src/types/next-auth.d.ts`, `web/src/lib/auth/options.ts`
  - `web/src/lib/api/client.ts`, `web/src/lib/api/useApi.ts`
- Test: `web/src/lib/auth/refreshAccount.test.ts`, `web/src/lib/api/client.test.ts`, `web/src/lib/format.test.ts`

**Interfaces:**
- Produce:
  - Tipos:
    - `BillingStatus = 'trialing'|'active'|'past_due'|'expired'|'complimentary'`
    - `PlanQuantities = {pharmacies:number; centers:number; users:number}`
    - `SessionBilling = {status: BillingStatus; trial_ends_at: string|null; purge_scheduled_at: string|null; limits: PlanQuantities}`
    - `SessionData.billing: SessionBilling | null`
  - `REFRESH_INTERVAL_MS = 5 * 60 * 1000`.
  - `needsRefresh(refreshedAt: number | undefined, now: number): boolean`.
  - `refreshAccount(accessToken: string): Promise<{ status: 'ok'; account: SessionData } | { status: 'unauthorized' } | { status: 'error' }>`.
  - JWT: `token.refreshedAt: number`. Con `trigger === 'update'` se fuerza el refresco. Si `/auth/me` responde 401, se borran `token.account` y `token.accessToken`.
  - `createApiClient({ token, onUnauthorized, onSubscriptionRequired })`. El nuevo callback se llama con un 402 `SUBSCRIPTION_REQUIRED` y token.
  - `formatMoney(cents: number, currency: string): string`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/lib/auth/refreshAccount.test.ts`:

```ts
import { needsRefresh, REFRESH_INTERVAL_MS, refreshAccount } from './refreshAccount'

describe('needsRefresh', () => {
  it('refresca si nunca se ha refrescado o si ha pasado el intervalo', () => {
    expect(needsRefresh(undefined, 1000)).toBe(true)
    expect(needsRefresh(1000, 1000 + REFRESH_INTERVAL_MS - 1)).toBe(false)
    expect(needsRefresh(1000, 1000 + REFRESH_INTERVAL_MS)).toBe(true)
  })
})

describe('refreshAccount', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('devuelve la sesión nueva si /auth/me responde 200', async () => {
    const account = { user: { id: 1 }, billing: { status: 'active' } }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: account }), { status: 200 })))

    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'ok', account })
    expect(fetch).toHaveBeenCalledWith(expect.stringContaining('/auth/me'), expect.objectContaining({ headers: expect.objectContaining({ Authorization: 'Bearer tok' }) }))
  })

  it('distingue 401 (sesión revocada) de otros fallos', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 401 })))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'unauthorized' })

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 500 })))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })

    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('network')))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })
  })

  it('una cuenta caducada (402 en otras rutas) sigue refrescando bien porque /auth/me responde 200', async () => {
    const account = { user: { id: 1 }, billing: { status: 'expired' } }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: account }), { status: 200 })))

    await expect(refreshAccount('tok')).resolves.toMatchObject({ status: 'ok' })
  })
})
```

`web/src/lib/api/client.test.ts`:

```ts
import MockAdapter from 'axios-mock-adapter'

import { createApiClient } from './client'

describe('createApiClient', () => {
  it('llama a onSubscriptionRequired con un 402 SUBSCRIPTION_REQUIRED y token', async () => {
    const onSubscriptionRequired = vi.fn()
    const client = createApiClient({ token: 't', onSubscriptionRequired })
    new MockAdapter(client).onGet('/account').reply(402, { message: 'x', code: 'SUBSCRIPTION_REQUIRED' })

    await expect(client.get('/account')).rejects.toMatchObject({ status: 402, code: 'SUBSCRIPTION_REQUIRED' })
    expect(onSubscriptionRequired).toHaveBeenCalledTimes(1)
  })

  it('envía el Bearer y llama a onUnauthorized solo con token', async () => {
    const onUnauthorized = vi.fn()
    const client = createApiClient({ token: 't', onUnauthorized })
    const mock = new MockAdapter(client)
    mock.onGet('/me').reply(config => [config.headers?.Authorization === 'Bearer t' ? 401 : 500, {}])

    await expect(client.get('/me')).rejects.toMatchObject({ status: 401 })
    expect(onUnauthorized).toHaveBeenCalledTimes(1)

    const anonymous = createApiClient({ onUnauthorized })
    new MockAdapter(anonymous).onGet('/me').reply(401, {})
    await expect(anonymous.get('/me')).rejects.toMatchObject({ status: 401 })
    expect(onUnauthorized).toHaveBeenCalledTimes(1)
  })
})
```

Añadir a `web/src/lib/format.test.ts`:

```ts
import { formatMoney } from './format'

describe('formatMoney', () => {
  it('formatea céntimos en euros es-ES', () => {
    expect(formatMoney(23668, 'eur')).toBe('236,68 €')
    expect(formatMoney(0, 'eur')).toBe('0,00 €')
  })
})
```

(Instalar `pnpm add -D axios-mock-adapter`.)

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib`
Resultado esperado: FAIL con `Failed to resolve import "./refreshAccount"`.

- [ ] **Paso 3: Implementar**

En `web/src/lib/api/types.ts` añadir:

```ts
export type BillingStatus = 'trialing' | 'active' | 'past_due' | 'expired' | 'complimentary'

export type PlanQuantities = { pharmacies: number; centers: number; users: number }

export type SessionBilling = {
  status: BillingStatus
  trial_ends_at: string | null
  purge_scheduled_at: string | null
  limits: PlanQuantities
}
```

y en `SessionData` añadir `billing: SessionBilling | null`.

`web/src/lib/auth/refreshAccount.ts`:

```ts
import { API_URL } from '@/lib/api/client'
import type { SessionData } from '@/lib/api/types'

export const REFRESH_INTERVAL_MS = 5 * 60 * 1000

export function needsRefresh(refreshedAt: number | undefined, now: number): boolean {
  return refreshedAt === undefined || now - refreshedAt >= REFRESH_INTERVAL_MS
}

export type RefreshResult = { status: 'ok'; account: SessionData } | { status: 'unauthorized' } | { status: 'error' }

export async function refreshAccount(accessToken: string): Promise<RefreshResult> {
  try {
    const response = await fetch(`${API_URL}/auth/me`, {
      headers: { Authorization: `Bearer ${accessToken}`, Accept: 'application/json' },
      cache: 'no-store',
    })

    if (response.status === 401) return { status: 'unauthorized' }
    if (!response.ok) return { status: 'error' }

    const body = (await response.json()) as { data: SessionData }

    return { status: 'ok', account: body.data }
  } catch {
    return { status: 'error' }
  }
}
```

En `web/src/types/next-auth.d.ts`, dentro de `JWT`, añadir `refreshedAt?: number`.

En `web/src/lib/auth/options.ts`, sustituir el callback `jwt` por:

```ts
    async jwt({ token, user, trigger }) {
      if (user) {
        token.accessToken = user.accessToken
        token.account = user.account
        token.refreshedAt = Date.now()

        return token
      }

      if (token.accessToken && (trigger === 'update' || needsRefresh(token.refreshedAt, Date.now()))) {
        const result = await refreshAccount(token.accessToken)

        if (result.status === 'ok') {
          token.account = result.account
          token.refreshedAt = Date.now()
        } else if (result.status === 'unauthorized') {
          // Token revocado (suspensión, contraseña cambiada, caducidad): la sesión deja de ser válida.
          delete token.account
          delete token.accessToken
        }
      }

      return token
    },
```

(Con `import { needsRefresh, refreshAccount } from './refreshAccount'`.)

En `web/src/lib/api/client.ts`:
- ampliar `ClientOptions` con `onSubscriptionRequired?: () => void`;
- en el interceptor, después de la comprobación del 401:

```ts
      if (apiError.status === 402 && apiError.code === 'SUBSCRIPTION_REQUIRED' && token) onSubscriptionRequired?.()
```

En `web/src/lib/api/useApi.ts`:

```ts
export function useApi(): AxiosInstance {
  const { data, update } = useSession()
  const router = useRouter()
  const token = data?.accessToken

  return useMemo(
    () =>
      createApiClient({
        token,
        onUnauthorized: () => {
          handleUnauthorized(() => signOut({ callbackUrl: loginCallbackUrl(window.location) }))
        },
        onSubscriptionRequired: () => {
          // La sesión tenía un estado de cobro antiguo: refrescarla hace que el layout muestre el bloqueo.
          void update().then(() => router.refresh())
        },
      }),
    [token, update, router]
  )
}
```

(Con `import { useRouter } from 'next/navigation'`.)

En `web/src/lib/format.ts`:

```ts
const moneyFormatters = new Map<string, Intl.NumberFormat>()

export function formatMoney(cents: number, currency: string): string {
  const key = currency.toUpperCase()
  let formatter = moneyFormatters.get(key)

  if (!formatter) {
    formatter = new Intl.NumberFormat('es-ES', { style: 'currency', currency: key })
    moneyFormatters.set(key, formatter)
  }

  return formatter.format(cents / 100)
}
```

**Nota:** si `Intl` produce un espacio duro (U+00A0) entre el número y el símbolo, la prueba debe usar ese mismo carácter (`'236,68 €'`). Hay que documentarlo.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): sesión refrescada contra /auth/me, facturación en la sesión y gestión del 402

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: Precios, calculadora y selector de plan

**Archivos:**
- Crear:
  - `web/src/features/billing/calculator.ts`, `web/src/features/billing/api.ts`
  - `web/src/features/billing/PlanSelector.tsx`
- Modificar: `web/src/lib/api/types.ts` (`Pricing`), `web/src/i18n/es.ts` (`billing`)
- Test: `web/src/features/billing/calculator.test.ts`, `web/src/features/billing/PlanSelector.test.tsx`

**Interfaces:**
- Produce:
  - Tipo `Pricing = {currency: string; tax_percent: number; unit_amounts: PlanQuantities; limits: Record<keyof PlanQuantities, {min:number; max:number}>}`.
  - `quote(plan: PlanQuantities, pricing: Pricing): {lines: {resource, quantity, unitAmount, amount}[]; subtotal; tax; total}`, que copia exactamente el redondeo de la API: `Math.floor((subtotal * pct + 50) / 100)`.
  - `PLAN_RESOURCES = ['pharmacies','centers','users'] as const`.
  - `usePricing()` (con la clave `billingKeys.pricing`), que usa `publicApi`.
  - `<PlanSelector value onChange pricing? pricingError? minimums? />`:
    - un campo numérico con botones − y + por recurso, limitado a min/max y al mínimo de uso (`minimums`);
    - muestra el desglose y el total al mes con IVA;
    - si no hay precios, muestra el aviso `pricingError` y sigue funcionando.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/billing/calculator.test.ts`:

```ts
import { quote } from './calculator'

const pricing = {
  currency: 'eur',
  tax_percent: 21,
  unit_amounts: { pharmacies: 4900, centers: 2900, users: 990 },
  limits: { pharmacies: { min: 1, max: 50 }, centers: { min: 0, max: 200 }, users: { min: 1, max: 500 } },
}

describe('quote', () => {
  it('coincide con el cálculo de la API', () => {
    const q = quote({ pharmacies: 2, centers: 2, users: 4 }, pricing)

    expect(q.subtotal).toBe(19560)
    expect(q.tax).toBe(4108)
    expect(q.total).toBe(23668)
    expect(q.lines.map(l => l.amount)).toEqual([9800, 5800, 3960])
  })

  it('redondea el IVA igual que la API', () => {
    expect(quote({ pharmacies: 1, centers: 0, users: 1 }, { ...pricing, unit_amounts: { pharmacies: 1000, centers: 0, users: 50 } }).tax).toBe(221)
  })
})
```

`web/src/features/billing/PlanSelector.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'

import { es } from '@/i18n/es'
import type { PlanQuantities } from '@/lib/api/types'

import { PlanSelector } from './PlanSelector'

const pricing = {
  currency: 'eur',
  tax_percent: 21,
  unit_amounts: { pharmacies: 4900, centers: 2900, users: 990 },
  limits: { pharmacies: { min: 1, max: 2 }, centers: { min: 0, max: 200 }, users: { min: 1, max: 500 } },
}

function Harness(props: { minimums?: Partial<PlanQuantities>; withPricing?: boolean }) {
  const [plan, setPlan] = useState<PlanQuantities>({ pharmacies: 1, centers: 0, users: 1 })

  return (
    <PlanSelector
      value={plan}
      onChange={setPlan}
      pricing={props.withPricing === false ? undefined : pricing}
      pricingError={props.withPricing === false ? 'Los precios no están disponibles' : undefined}
      minimums={props.minimums}
    />
  )
}

describe('PlanSelector', () => {
  it('suma y resta respetando los límites y actualiza el total', async () => {
    render(<Harness />)
    const addPharmacy = screen.getByRole('button', { name: es.billing.increase(es.billing.resources.pharmacies) })

    await userEvent.click(addPharmacy)
    await userEvent.click(addPharmacy)

    expect(screen.getByLabelText(es.billing.resources.pharmacies)).toHaveValue(2)
    expect(addPharmacy).toBeDisabled()
    // 2 × 49,00 + 1 × 9,90 = 107,90; IVA 21 % = 22,66; total 130,56
    expect(screen.getByTestId('plan-total')).toHaveTextContent('130,56')
  })

  it('no baja del uso actual', () => {
    render(<Harness minimums={{ users: 1 }} />)

    expect(screen.getByRole('button', { name: es.billing.decrease(es.billing.resources.users) })).toBeDisabled()
  })

  it('sin precios muestra el aviso y deja elegir cantidades', async () => {
    render(<Harness withPricing={false} />)

    expect(screen.getByText('Los precios no están disponibles')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.billing.increase(es.billing.resources.centers) }))
    expect(screen.getByLabelText(es.billing.resources.centers)).toHaveValue(1)
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/billing`
Resultado esperado: FAIL con `Failed to resolve import "./calculator"`.

- [ ] **Paso 3: Implementar**

Añadir en `es.ts`, al mismo nivel que `platform`:

```ts
  billing: {
    title: 'Mi suscripción',
    resources: { pharmacies: 'Farmacias', centers: 'Centros', users: 'Trabajadores' },
    resourceHelp: {
      pharmacies: 'Oficinas de farmacia que gestionas.',
      centers: 'Centros (residencias, clínicas…) a los que das servicio.',
      users: 'Personas con acceso, incluido tú.',
    },
    increase: (resource: string) => `Añadir ${resource.toLowerCase()}`,
    decrease: (resource: string) => `Quitar ${resource.toLowerCase()}`,
    perUnit: (amount: string) => `${amount}/mes cada uno`,
    subtotal: 'Subtotal',
    tax: (pct: number) => `IVA (${pct} %)`,
    totalPerMonth: 'Total al mes',
    status: {
      trialing: 'En prueba',
      active: 'Activa',
      past_due: 'Pago pendiente',
      expired: 'Bloqueada',
      complimentary: 'Cortesía',
    },
  },
```

Añadir el tipo `Pricing` en `types.ts`:

```ts
export type Pricing = {
  currency: string
  tax_percent: number
  unit_amounts: PlanQuantities
  limits: Record<keyof PlanQuantities, { min: number; max: number }>
}
```

`web/src/features/billing/calculator.ts`:

```ts
import type { PlanQuantities, Pricing } from '@/lib/api/types'

export const PLAN_RESOURCES = ['pharmacies', 'centers', 'users'] as const satisfies readonly (keyof PlanQuantities)[]

export type QuoteLine = { resource: keyof PlanQuantities; quantity: number; unitAmount: number; amount: number }

/** Copia exacta de App\Support\Billing\PlanCalculator (API). Informativo: cobra Stripe. */
export function quote(plan: PlanQuantities, pricing: Pricing) {
  const lines: QuoteLine[] = PLAN_RESOURCES.map(resource => ({
    resource,
    quantity: plan[resource],
    unitAmount: pricing.unit_amounts[resource],
    amount: plan[resource] * pricing.unit_amounts[resource],
  }))
  const subtotal = lines.reduce((sum, line) => sum + line.amount, 0)
  const tax = Math.floor((subtotal * pricing.tax_percent + 50) / 100)

  return { lines, subtotal, tax, total: subtotal + tax }
}
```

`web/src/features/billing/api.ts`:

```ts
'use client'

import { useQuery } from '@tanstack/react-query'

import { publicApi } from '@/lib/api/client'
import type { Pricing } from '@/lib/api/types'

export const billingKeys = {
  all: ['billing'] as const,
  pricing: ['billing', 'pricing'] as const,
  summary: ['billing', 'summary'] as const,
}

export function usePricing() {
  return useQuery({
    queryKey: billingKeys.pricing,
    queryFn: async () => (await publicApi.get<{ data: Pricing }>('/public/pricing')).data.data,
    staleTime: 60 * 60 * 1000,
  })
}
```

`web/src/features/billing/PlanSelector.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import RemoveOutlined from '@mui/icons-material/RemoveOutlined'
import { Alert, Divider, IconButton, Stack, TextField, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { PlanQuantities, Pricing } from '@/lib/api/types'
import { formatMoney } from '@/lib/format'

import { PLAN_RESOURCES, quote } from './calculator'

const FALLBACK_LIMITS = { pharmacies: { min: 1, max: 50 }, centers: { min: 0, max: 200 }, users: { min: 1, max: 500 } }

type Props = {
  value: PlanQuantities
  onChange: (plan: PlanQuantities) => void
  pricing?: Pricing
  pricingError?: string
  minimums?: Partial<PlanQuantities>
}

export function PlanSelector({ value, onChange, pricing, pricingError, minimums = {} }: Props) {
  const limits = pricing?.limits ?? FALLBACK_LIMITS
  const result = pricing ? quote(value, pricing) : null

  const bounds = (resource: keyof PlanQuantities) => ({
    min: Math.max(limits[resource].min, minimums[resource] ?? 0),
    max: limits[resource].max,
  })

  const set = (resource: keyof PlanQuantities, next: number) => {
    const { min, max } = bounds(resource)
    if (Number.isNaN(next)) return
    onChange({ ...value, [resource]: Math.min(max, Math.max(min, Math.trunc(next))) })
  }

  return (
    <Stack spacing={2}>
      {pricingError && <Alert severity="warning">{pricingError}</Alert>}
      {PLAN_RESOURCES.map(resource => {
        const label = es.billing.resources[resource]
        const { min, max } = bounds(resource)

        return (
          <Stack key={resource} direction="row" spacing={1} alignItems="center">
            <Stack sx={{ flexGrow: 1 }}>
              <Typography fontWeight={600}>{label}</Typography>
              <Typography variant="body2" color="text.secondary">
                {es.billing.resourceHelp[resource]}
                {pricing ? ` · ${es.billing.perUnit(formatMoney(pricing.unit_amounts[resource], pricing.currency))}` : ''}
              </Typography>
            </Stack>
            <IconButton
              aria-label={es.billing.decrease(label)}
              onClick={() => set(resource, value[resource] - 1)}
              disabled={value[resource] <= min}
            >
              <RemoveOutlined />
            </IconButton>
            <TextField
              id={`plan-${resource}`}
              label={label}
              type="number"
              value={value[resource]}
              onChange={event => set(resource, Number(event.target.value))}
              slotProps={{ htmlInput: { min, max, inputMode: 'numeric' } }}
              sx={{ width: 96 }}
            />
            <IconButton
              aria-label={es.billing.increase(label)}
              onClick={() => set(resource, value[resource] + 1)}
              disabled={value[resource] >= max}
            >
              <AddOutlined />
            </IconButton>
          </Stack>
        )
      })}
      {result && pricing && (
        <Stack spacing={0.5}>
          <Divider />
          <Stack direction="row" justifyContent="space-between">
            <Typography color="text.secondary">{es.billing.subtotal}</Typography>
            <Typography>{formatMoney(result.subtotal, pricing.currency)}</Typography>
          </Stack>
          <Stack direction="row" justifyContent="space-between">
            <Typography color="text.secondary">{es.billing.tax(pricing.tax_percent)}</Typography>
            <Typography>{formatMoney(result.tax, pricing.currency)}</Typography>
          </Stack>
          <Stack direction="row" justifyContent="space-between">
            <Typography fontWeight={700}>{es.billing.totalPerMonth}</Typography>
            <Typography fontWeight={700} data-testid="plan-total">
              {formatMoney(result.total, pricing.currency)}
            </Typography>
          </Stack>
        </Stack>
      )}
    </Stack>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): calculadora de precio y selector de plan

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Alta autónoma (`/registro`) y páginas legales

**Archivos:**
- Crear:
  - `web/src/features/signup/schemas.ts`, `web/src/features/signup/SignupWizard.tsx`
  - `web/src/app/(public)/layout.tsx`, `web/src/app/(public)/registro/page.tsx`
  - `web/src/app/(public)/legal/condiciones/page.tsx`, `web/src/app/(public)/legal/privacidad/page.tsx`
  - `web/src/content/legal.ts`
- Modificar: `web/src/i18n/es.ts` (`signup`, `legal`), `web/src/features/auth/LoginForm.tsx` (enlace a registro)
- Test: `web/src/features/signup/schemas.test.ts`, `web/src/features/signup/SignupWizard.test.tsx`

**Interfaces:**
- Consume: `PlanSelector`, `usePricing`, `publicApi`, `applyFieldErrors` y `toApiError`.
- Produce:
  - `signupSchema` (Zod) y `SignupInput = {plan, tenant:{name,cif}, pharmacy:{name,province,phone}, owner:{name,last_name,email}, accept_terms:boolean, accept_privacy:boolean}`.
  - `SIGNUP_FIELDS`.
  - El asistente en 3 pasos, "Tu plan", "Tu farmacia" y "Tus datos", que envía a `POST /public/signup`. Si va bien, muestra la pantalla "Revisa tu email". Si llega un 422 de un paso anterior, vuelve a ese paso y marca el campo.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/signup/schemas.test.ts`:

```ts
import { emptySignup, signupSchema } from './schemas'

describe('signupSchema', () => {
  it('exige condiciones, privacidad y datos mínimos', () => {
    const result = signupSchema.safeParse(emptySignup)
    const paths = result.error?.issues.map(i => i.path.join('.'))

    expect(paths).toEqual(
      expect.arrayContaining(['tenant.name', 'pharmacy.name', 'owner.name', 'owner.email', 'accept_terms', 'accept_privacy'])
    )
  })

  it('acepta un alta completa', () => {
    expect(
      signupSchema.safeParse({
        ...emptySignup,
        tenant: { name: 'Farmacia Sol', cif: '' },
        pharmacy: { name: 'Farmacia Sol', province: 'Valencia', phone: '' },
        owner: { name: 'Ana', last_name: '', email: 'ana@sol.es' },
        accept_terms: true,
        accept_privacy: true,
      }).success
    ).toBe(true)
  })
})
```

`web/src/features/signup/SignupWizard.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { SignupWizard } from './SignupWizard'

const get = vi.fn()
const post = vi.fn()
vi.mock('@/lib/api/client', () => ({ publicApi: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) } }))

function renderWizard() {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <SignupWizard />
    </QueryClientProvider>
  )
}

const pricing = {
  currency: 'eur',
  tax_percent: 21,
  unit_amounts: { pharmacies: 4900, centers: 2900, users: 990 },
  limits: { pharmacies: { min: 1, max: 50 }, centers: { min: 0, max: 200 }, users: { min: 1, max: 500 } },
}

async function fillAll() {
  await userEvent.click(screen.getByRole('button', { name: es.signup.next }))
  await userEvent.type(screen.getByLabelText(es.signup.tenantName), 'Farmacia Sol')
  await userEvent.type(screen.getByLabelText(es.signup.pharmacyName), 'Farmacia Sol Centro')
  await userEvent.click(screen.getByRole('button', { name: es.signup.next }))
  await userEvent.type(screen.getByLabelText(es.signup.ownerName), 'Ana')
  await userEvent.type(screen.getByLabelText(es.signup.ownerEmail), 'ana@sol.es')
  await userEvent.click(screen.getByLabelText(es.signup.acceptTerms))
  await userEvent.click(screen.getByLabelText(es.signup.acceptPrivacy))
  await userEvent.click(screen.getByRole('button', { name: es.signup.submit }))
}

describe('SignupWizard', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: { data: pricing } })
    post.mockReset()
  })

  it('envía el alta con el plan y muestra la confirmación', async () => {
    post.mockResolvedValue({ data: { data: { message: 'Cuenta creada. Revisa tu email…' } } })
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(post).toHaveBeenCalledWith('/public/signup', expect.objectContaining({ plan: { pharmacies: 1, centers: 0, users: 1 }, accept_terms: true }))
    expect(await screen.findByText('Cuenta creada. Revisa tu email…')).toBeInTheDocument()
  })

  it('vuelve al paso del campo con error de la API', async () => {
    post.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { 'tenant.name': ['Nombre no válido'] }))
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByText('Nombre no válido')).toBeInTheDocument()
    expect(screen.getByLabelText(es.signup.tenantName)).toBeVisible()
  })

  it('si los precios fallan deja registrarse igualmente', async () => {
    get.mockRejectedValue(new ApiError(503, 'HTTP_ERROR', 'Los precios no están disponibles en este momento. Inténtalo de nuevo más tarde.'))
    renderWizard()

    expect(await screen.findByText('Los precios no están disponibles en este momento. Inténtalo de nuevo más tarde.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.signup.next })).toBeEnabled()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/signup`
Resultado esperado: FAIL con `Failed to resolve import "./schemas"`.

- [ ] **Paso 3: Implementar**

Añadir en `es.ts`:

```ts
  signup: {
    title: 'Prueba Gesfar 15 días gratis',
    subtitle: 'Sin tarjeta. Al terminar la prueba eliges si continúas.',
    steps: ['Tu plan', 'Tu farmacia', 'Tus datos'],
    next: 'Continuar',
    back: 'Atrás',
    submit: 'Crear mi cuenta',
    tenantName: 'Nombre comercial',
    tenantNameHelp: 'Cómo se llamará tu cuenta en Gesfar.',
    cif: 'CIF (opcional)',
    pharmacyName: 'Nombre de tu farmacia',
    province: 'Provincia',
    phone: 'Teléfono',
    ownerName: 'Nombre',
    ownerLastName: 'Apellidos',
    ownerEmail: 'Email',
    ownerEmailHelp: 'Te enviaremos un enlace para crear tu contraseña.',
    acceptTerms: 'Acepto las condiciones del servicio',
    acceptPrivacy: 'Acepto la política de privacidad',
    termsLink: 'Leer condiciones',
    privacyLink: 'Leer política de privacidad',
    doneTitle: '¡Listo!',
    goToLogin: 'Ir al acceso',
    haveAccount: '¿Ya tienes cuenta? Entra',
  },
  legal: { termsTitle: 'Condiciones del servicio', privacyTitle: 'Política de privacidad', back: 'Volver' },
```

y en `es.auth.login` la clave `noAccount: '¿No tienes cuenta? Prueba Gesfar 15 días gratis'`.

`web/src/features/signup/schemas.ts`:

```ts
import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'

const required = (max = 255) => z.string().trim().min(1, es.validation.required).max(max, es.validation.max(max))
const optional = (max = 255) => z.string().trim().max(max, es.validation.max(max))
const mustAccept = z.boolean().refine(v => v, { message: es.validation.required })

export const signupSchema = z.object({
  plan: z.object({ pharmacies: z.number().int(), centers: z.number().int(), users: z.number().int() }),
  tenant: z.object({ name: required(), cif: optional(20) }),
  pharmacy: z.object({ name: required(), province: optional(100), phone: optional(30) }),
  owner: z.object({ name: required(), last_name: optional(), email: z.string().trim().min(1, es.validation.required).email(es.validation.email) }),
  accept_terms: mustAccept,
  accept_privacy: mustAccept,
})
export type SignupInput = z.infer<typeof signupSchema>

export const STEP_FIELDS: readonly (readonly Path<SignupInput>[])[] = [
  ['plan.pharmacies', 'plan.centers', 'plan.users'],
  ['tenant.name', 'tenant.cif', 'pharmacy.name', 'pharmacy.province', 'pharmacy.phone'],
  ['owner.name', 'owner.last_name', 'owner.email', 'accept_terms', 'accept_privacy'],
]
export const SIGNUP_FIELDS = STEP_FIELDS.flat()

export const emptySignup: SignupInput = {
  plan: { pharmacies: 1, centers: 0, users: 1 },
  tenant: { name: '', cif: '' },
  pharmacy: { name: '', province: '', phone: '' },
  owner: { name: '', last_name: '', email: '' },
  accept_terms: false,
  accept_privacy: false,
}
```

`web/src/features/signup/SignupWizard.tsx` debe cumplir:
- usa `useForm<SignupInput>({ resolver: zodResolver(signupSchema), defaultValues: emptySignup })` y guarda el paso actual en `useState` (0..2), con un `Stepper` de MUI cuyas etiquetas salen de `es.signup.steps`;
- **paso 0:** `<Controller name="plan">` renderiza `PlanSelector` con `pricing={pricing.data}` y `pricingError={pricing.error ? toApiError(pricing.error).message : undefined}`;
- **paso 1:** TextField con `register` para `tenant.name` (con su texto de ayuda), `tenant.cif`, `pharmacy.name`, `pharmacy.province` y `pharmacy.phone`;
- **paso 2:** `owner.name`, `owner.last_name` y `owner.email` (con su texto de ayuda), más dos `Controller` con `FormControlLabel` y `Checkbox` para `accept_terms` y `accept_privacy`, cada uno con un `Link` (`target="_blank"`) a `/legal/condiciones` y `/legal/privacidad`;
- "Continuar" llama a `trigger(STEP_FIELDS[step])` y avanza solo si es válido; "Atrás" retrocede;
- al enviar, `publicApi.post('/public/signup', values)`:
  - si va bien, pone `done = response.data.data.message` y muestra una `Alert` de éxito con `es.signup.doneTitle` y un botón a `/login`;
  - si va mal, aplica `applyFieldErrors(apiError, setError, SIGNUP_FIELDS)`. Si se aplicó, cambia al primer paso que contenga alguno de los campos con error (`STEP_FIELDS.findIndex(fields => fields.some(f => f in apiError.fieldErrors))`); si no, muestra una `Alert` con `apiError.message`.

La implementación completa del componente:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import {
  Alert,
  Button,
  Checkbox,
  FormControlLabel,
  FormHelperText,
  Grid,
  Link as MuiLink,
  Stack,
  Step,
  StepLabel,
  Stepper,
  TextField,
} from '@mui/material'
import Link from 'next/link'
import { useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { PlanSelector } from '@/features/billing/PlanSelector'
import { usePricing } from '@/features/billing/api'
import { es } from '@/i18n/es'
import { publicApi } from '@/lib/api/client'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

import { emptySignup, SIGNUP_FIELDS, signupSchema, STEP_FIELDS, type SignupInput } from './schemas'

const s = es.signup

export function SignupWizard() {
  const pricing = usePricing()
  const [step, setStep] = useState(0)
  const [done, setDone] = useState<string | null>(null)
  const [formError, setFormError] = useState<string | null>(null)
  const { control, register, handleSubmit, trigger, setError, formState } = useForm<SignupInput>({
    resolver: zodResolver(signupSchema),
    defaultValues: emptySignup,
  })
  const err = (path: string) =>
    path.split('.').reduce<unknown>((acc, key) => (acc && typeof acc === 'object' ? (acc as Record<string, unknown>)[key] : undefined), formState.errors) as
      | { message?: string }
      | undefined

  if (done) {
    return (
      <Stack spacing={2}>
        <Alert severity="success" title={s.doneTitle}>
          {done}
        </Alert>
        <Button component={Link} href="/login" variant="contained">
          {s.goToLogin}
        </Button>
      </Stack>
    )
  }

  const next = async () => {
    if (await trigger(STEP_FIELDS[step])) setStep(step + 1)
  }

  const onSubmit = handleSubmit(async values => {
    setFormError(null)
    try {
      const response = await publicApi.post<{ data: { message: string } }>('/public/signup', values)
      setDone(response.data.data.message)
    } catch (error) {
      const apiError = toApiError(error)
      if (applyFieldErrors(apiError, setError, SIGNUP_FIELDS)) {
        const target = STEP_FIELDS.findIndex(fields => fields.some(field => field in apiError.fieldErrors))
        if (target >= 0) setStep(target)
      } else {
        setFormError(apiError.message)
      }
    }
  })

  const field = (name: Parameters<typeof register>[0], label: string, helper?: string) => (
    <TextField label={label} {...register(name)} error={!!err(name)} helperText={err(name)?.message ?? helper} />
  )

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      <Stepper activeStep={step} alternativeLabel>
        {s.steps.map(label => (
          <Step key={label}>
            <StepLabel>{label}</StepLabel>
          </Step>
        ))}
      </Stepper>
      {formError && <Alert severity="error">{formError}</Alert>}

      <Stack spacing={2} sx={{ display: step === 0 ? 'flex' : 'none' }}>
        <Controller
          control={control}
          name="plan"
          render={({ field: plan }) => (
            <PlanSelector
              value={plan.value}
              onChange={plan.onChange}
              pricing={pricing.data}
              pricingError={pricing.error ? toApiError(pricing.error).message : undefined}
            />
          )}
        />
      </Stack>

      <Grid container spacing={2} sx={{ display: step === 1 ? 'flex' : 'none' }}>
        <Grid size={{ xs: 12, md: 8 }}>{field('tenant.name', s.tenantName, s.tenantNameHelp)}</Grid>
        <Grid size={{ xs: 12, md: 4 }}>{field('tenant.cif', s.cif)}</Grid>
        <Grid size={12}>{field('pharmacy.name', s.pharmacyName)}</Grid>
        <Grid size={{ xs: 12, md: 6 }}>{field('pharmacy.province', s.province)}</Grid>
        <Grid size={{ xs: 12, md: 6 }}>{field('pharmacy.phone', s.phone)}</Grid>
      </Grid>

      <Stack spacing={2} sx={{ display: step === 2 ? 'flex' : 'none' }}>
        <Grid container spacing={2}>
          <Grid size={{ xs: 12, md: 6 }}>{field('owner.name', s.ownerName)}</Grid>
          <Grid size={{ xs: 12, md: 6 }}>{field('owner.last_name', s.ownerLastName)}</Grid>
          <Grid size={12}>{field('owner.email', s.ownerEmail, s.ownerEmailHelp)}</Grid>
        </Grid>
        {(['accept_terms', 'accept_privacy'] as const).map(name => (
          <Controller
            key={name}
            control={control}
            name={name}
            render={({ field: box, fieldState }) => (
              <Stack>
                <FormControlLabel
                  control={<Checkbox checked={box.value} onChange={e => box.onChange(e.target.checked)} />}
                  label={name === 'accept_terms' ? s.acceptTerms : s.acceptPrivacy}
                />
                <MuiLink
                  component={Link}
                  href={name === 'accept_terms' ? '/legal/condiciones' : '/legal/privacidad'}
                  target="_blank"
                  variant="body2"
                >
                  {name === 'accept_terms' ? s.termsLink : s.privacyLink}
                </MuiLink>
                {fieldState.error && <FormHelperText error>{fieldState.error.message}</FormHelperText>}
              </Stack>
            )}
          />
        ))}
      </Stack>

      <Stack direction="row" justifyContent="space-between">
        <Button onClick={() => setStep(step - 1)} disabled={step === 0}>
          {s.back}
        </Button>
        {step < 2 ? (
          <Button variant="contained" onClick={() => void next()}>
            {s.next}
          </Button>
        ) : (
          <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
            {s.submit}
          </Button>
        )}
      </Stack>
    </Stack>
  )
}
```

`web/src/app/(public)/layout.tsx`: devuelve `children` (sin guard).

`web/src/app/(public)/registro/page.tsx`:
- es un componente de servidor que llama a `redirectIfAuthenticated()`;
- renderiza un `Card` centrado de ancho máximo 720, con `es.signup.title` y `es.signup.subtitle`, `<SignupWizard />` y un enlace `es.signup.haveAccount` a `/login`;
- `metadata.title = es.signup.title`.

`web/src/content/legal.ts`:
- exporta `termsSections` y `privacySections` como `{ heading: string; body: string }[]`, con un borrador en español que cubra:
  - **Condiciones:** objeto, alta y prueba de 15 días, precio y facturación por Stripe, cambio de plan y prorrateo, impago y bloqueo, borrado de datos a los 30 días del bloqueo, responsabilidades y legislación española;
  - **Privacidad:** responsable del tratamiento (dejar visible el texto «[Razón social, NIF y domicilio del responsable]» para rellenar), finalidad, base jurídica, encargados (Stripe, proveedor de hosting en la UE), conservación (incluido el borrado a los 30 días), derechos ARSULIPO y contacto.
- Encabeza el archivo con el comentario `// BORRADOR: requiere revisión legal antes de producción (ver backlog hito 7).`

Las páginas `legal/condiciones` y `legal/privacidad` renderizan esas secciones con `Typography` (h1 con el título de `es.legal` y un h2 y párrafo por sección). Llevan `metadata.title`.

En `LoginForm.tsx`, debajo del enlace "¿Has olvidado tu contraseña?", añadir `<MuiLink component={Link} href="/registro">{es.auth.login.noAccount}</MuiLink>`.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint && pnpm build`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): alta autónoma con plan y prueba de 15 días, y páginas legales

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Página "Mi suscripción"

**Archivos:**
- Crear:
  - `web/src/features/billing/SubscriptionView.tsx`, `web/src/features/billing/ChangePlanDialog.tsx`
  - `web/src/features/billing/checkoutPolling.ts`
  - `web/src/app/(app)/suscripcion/page.tsx`
- Modificar:
  - `web/src/features/billing/api.ts` (`useBillingSummary`, `useCheckout`, `useChangePlan`, `usePortal`)
  - `web/src/lib/api/types.ts` (`BillingSummary`), `web/src/features/navigation/nav.ts`, `web/src/i18n/es.ts`
- Test: `web/src/features/billing/checkoutPolling.test.ts`, `web/src/features/billing/SubscriptionView.test.tsx`

**Interfaces:**
- Produce:
  - `BillingSummary = {status, trial_ends_at, billing_blocked_at, purge_scheduled_at, limits: PlanQuantities, usage: PlanQuantities, has_subscription: boolean, card: {brand,last4}|null, upcoming_invoice: {amount,currency,date}|null}`.
  - `useBillingSummary({ pollWhilePending: boolean })`. Con `refetchInterval` de 3 s mientras el estado no sea `active`, durante 60 s como máximo.
  - `confirmationState(status, startedAt, now): 'confirmed' | 'waiting' | 'slow'`.
  - Entrada de menú "Mi suscripción" en `/suscripcion` con el permiso `billing.manage`.
  - Al confirmarse el pago, la página llama a `update()` de `useSession` para refrescar `account.billing`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/billing/checkoutPolling.test.ts`:

```ts
import { confirmationState } from './checkoutPolling'

describe('confirmationState', () => {
  it('confirmado en cuanto la suscripción está activa', () => {
    expect(confirmationState('active', 0, 1000)).toBe('confirmed')
  })

  it('espera hasta 60 s y luego avisa de que puede tardar', () => {
    expect(confirmationState('trialing', 0, 59_000)).toBe('waiting')
    expect(confirmationState('trialing', 0, 60_000)).toBe('slow')
  })
})
```

`web/src/features/billing/SubscriptionView.test.tsx` (mockea `./api` y `next-auth/react`):

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { SubscriptionView } from './SubscriptionView'

const summary = vi.fn()
const checkout = vi.fn()
const portal = vi.fn()
vi.mock('./api', () => ({
  useBillingSummary: () => summary(),
  usePricing: () => ({ data: undefined, error: null }),
  useCheckout: () => ({ mutateAsync: checkout, isPending: false }),
  useChangePlan: () => ({ mutateAsync: vi.fn(), isPending: false }),
  usePortal: () => ({ mutateAsync: portal, isPending: false }),
}))
vi.mock('next-auth/react', () => ({ useSession: () => ({ update: vi.fn() }) }))

const base = {
  trial_ends_at: null,
  billing_blocked_at: null,
  purge_scheduled_at: null,
  limits: { pharmacies: 2, centers: 2, users: 4 },
  usage: { pharmacies: 1, centers: 0, users: 2 },
  card: null,
  upcoming_invoice: null,
}

describe('SubscriptionView', () => {
  beforeEach(() => {
    summary.mockReset()
    checkout.mockReset()
    portal.mockReset()
  })

  it('en prueba muestra el uso y el botón de activar, que redirige a Checkout', async () => {
    summary.mockReturnValue({ data: { ...base, status: 'trialing', has_subscription: false, trial_ends_at: '2099-01-01T00:00:00Z' }, isPending: false })
    checkout.mockResolvedValue('https://checkout.stripe.test/x')
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })

    render(<SubscriptionView checkoutResult={null} />)

    expect(screen.getByText('1 / 2')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.subscription.activate }))
    await userEvent.click(await screen.findByRole('button', { name: es.subscription.confirmPlan }))
    expect(checkout).toHaveBeenCalledWith({ pharmacies: 2, centers: 2, users: 4 })
    expect(assign).toHaveBeenCalledWith('https://checkout.stripe.test/x')
    vi.unstubAllGlobals()
  })

  it('con suscripción activa ofrece cambiar plan y el portal', () => {
    summary.mockReturnValue({ data: { ...base, status: 'active', has_subscription: true, card: { brand: 'visa', last4: '4242' } }, isPending: false })

    render(<SubscriptionView checkoutResult={null} />)

    expect(screen.getByRole('button', { name: es.subscription.changePlan })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.subscription.manageBilling })).toBeInTheDocument()
    expect(screen.getByText(/4242/)).toBeInTheDocument()
  })

  it('al volver de Checkout sin webhook aún muestra que se está confirmando', () => {
    summary.mockReturnValue({ data: { ...base, status: 'trialing', has_subscription: false }, isPending: false })

    render(<SubscriptionView checkoutResult="success" />)

    expect(screen.getByText(es.subscription.confirming)).toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/billing`
Resultado esperado: FAIL con `Failed to resolve import "./checkoutPolling"`.

- [ ] **Paso 3: Implementar**

Añadir en `es.ts`:

```ts
  subscription: {
    status: 'Estado',
    trialEnds: (date: string) => `Tu prueba termina el ${date}`,
    usage: 'Uso de tu plan',
    activate: 'Activar suscripción',
    changePlan: 'Cambiar plan',
    manageBilling: 'Facturas y método de pago',
    card: (brand: string, last4: string) => `Tarjeta ${brand.toUpperCase()} terminada en ${last4}`,
    nextInvoice: (amount: string, date: string) => `Próxima factura: ${amount} el ${date}`,
    confirming: 'Estamos confirmando tu pago con Stripe…',
    confirmingSlow: 'La confirmación está tardando más de lo normal. Puede tardar unos minutos; vuelve a cargar la página en un rato.',
    confirmed: '¡Suscripción activada! Gracias.',
    cancelled: 'Has cancelado el pago. Puedes activar tu suscripción cuando quieras.',
    complimentary: 'Tu cuenta es de cortesía: no necesitas suscripción.',
    planChanged: 'Plan actualizado. Stripe prorrateará la diferencia en tu próxima factura.',
    choosePlan: 'Elige tu plan',
    confirmPlan: 'Confirmar',
  },
```

y en `es.nav` la clave `subscription: 'Mi suscripción'`.

`web/src/features/billing/checkoutPolling.ts`:

```ts
import type { BillingStatus } from '@/lib/api/types'

export const CONFIRMATION_TIMEOUT_MS = 60_000

export function confirmationState(status: BillingStatus, startedAt: number, now: number): 'confirmed' | 'waiting' | 'slow' {
  if (status === 'active') return 'confirmed'

  return now - startedAt >= CONFIRMATION_TIMEOUT_MS ? 'slow' : 'waiting'
}
```

Hooks en `features/billing/api.ts` (con `useApi`):

```ts
export function useBillingSummary({ pollWhilePending }: { pollWhilePending: boolean }) {
  const api = useApi()

  return useQuery({
    queryKey: billingKeys.summary,
    queryFn: async () => (await api.get<{ data: BillingSummary }>('/billing')).data.data,
    refetchInterval: query => (pollWhilePending && query.state.data?.status !== 'active' ? 3000 : false),
  })
}

export function useCheckout() {
  const api = useApi()

  return useMutation({
    mutationFn: async (plan: PlanQuantities) => (await api.post<{ data: { url: string } }>('/billing/checkout', plan)).data.data.url,
  })
}

export function useChangePlan() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (plan: PlanQuantities) => (await api.put<{ data: BillingSummary }>('/billing/plan', plan)).data.data,
    onSuccess: summary => queryClient.setQueryData(billingKeys.summary, summary),
  })
}

export function usePortal() {
  const api = useApi()

  return useMutation({
    mutationFn: async () => (await api.post<{ data: { url: string } }>('/billing/portal')).data.data.url,
  })
}
```

`SubscriptionView.tsx`, con la prop `checkoutResult: 'success' | 'cancel' | null`:
- usa `useBillingSummary({ pollWhilePending: checkoutResult === 'success' })` y guarda `startedAt` en un `useRef(Date.now())`;
- un `useEffect` con un `setInterval` de 1 s actualiza `now`, que es el estado de `confirmationState`, solo mientras `checkoutResult === 'success'` y el estado no sea `confirmed`;
- cuando el estado pasa a `confirmed`, llama una sola vez a `void update()` (de `useSession`) y muestra una `Alert` de éxito con `es.subscription.confirmed`;
- si `checkoutResult === 'cancel'`, muestra una `Alert` informativa con `es.subscription.cancelled`;
- mientras carga muestra `CircularProgress`, y si hay error, una `Alert` con su mensaje y el botón "Reintentar" (`refetch`);
- la tarjeta "Estado" muestra:
  - un `StatusChip` con `es.billing.status[status]`;
  - si está en prueba, `es.subscription.trialEnds(formatDate(trial_ends_at))`;
  - si está bloqueada, la fecha de borrado;
  - la tarjeta de pago, si existe;
  - la próxima factura, si existe;
- la tarjeta "Uso de tu plan" muestra, por recurso, la etiqueta, el texto `usage/limit` (por ejemplo `1 / 2`) y una `LinearProgress` con `value = min(100, usage/limit*100)` (si el límite es 0, el valor es 0);
- botones según el estado:
  - `complimentary`: solo la `Alert` con `es.subscription.complimentary`;
  - sin suscripción (`has_subscription === false`): botón "Activar suscripción", que abre `ChangePlanDialog` en modo `checkout` con el plan inicial igual a los límites actuales y el mínimo igual al uso. Al confirmar, `const url = await checkout.mutateAsync(plan); window.location.assign(url)`;
  - con suscripción: "Cambiar plan" abre `ChangePlanDialog` en modo `change`; al confirmar, `changePlan.mutateAsync(plan)`, muestra el aviso `planChanged` y llama a `update()`. "Facturas y método de pago" hace `window.location.assign(await portal.mutateAsync())`;
  - **si la tarjeta no tiene suscripción pero el estado es `past_due`**, no aplica: con `past_due` siempre hay suscripción;
- los errores de las mutaciones salen en un aviso de notistack con `toApiError(e).message`, que incluye el texto de `PLAN_BELOW_USAGE`.

`ChangePlanDialog.tsx`:
- props `{ open, mode: 'checkout'|'change', initial: PlanQuantities, minimums: PlanQuantities, onClose, onConfirm(plan): Promise<void>, loading }`;
- es un `Dialog` con el título `es.subscription.choosePlan` y un `PlanSelector` (con `usePricing()`);
- botones "Cancelar" y "Confirmar".

`web/src/app/(app)/suscripcion/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { NotOwnerNotice, SubscriptionView } from '@/features/billing/SubscriptionView'
import { es } from '@/i18n/es'
import { requireTenantSession } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.billing.title }

export default async function SubscriptionPage({ searchParams }: { searchParams: Promise<{ checkout?: string }> }) {
  const session = await requireTenantSession()
  const { checkout } = await searchParams

  if (!session.account.permissions.includes('billing.manage')) {
    return <NotOwnerNotice />
  }

  return <SubscriptionView checkoutResult={checkout === 'success' || checkout === 'cancel' ? checkout : null} />
}
```

`SubscriptionView.tsx` exporta además `NotOwnerNotice`: una `Alert` informativa con `es.subscription.ownerOnly` ("Solo el titular de la cuenta puede gestionar la suscripción."). Hay que añadir esa cadena a `es.subscription`.

En `nav.ts`, añadir a `tenantNav`:

```ts
  { label: es.nav.subscription, href: '/suscripcion', icon: CreditCardOutlined, permission: 'billing.manage' },
```

(Con `import CreditCardOutlined from '@mui/icons-material/CreditCardOutlined'`.)

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint && pnpm build`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): página Mi suscripción con Checkout, cambio de plan y portal

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Aviso de prueba o impago y pantalla de bloqueo

**Archivos:**
- Crear:
  - `web/src/features/billing/banner.ts`, `web/src/features/billing/BillingBanner.tsx`, `web/src/features/billing/BlockedScreen.tsx`
  - `web/src/app/(app)/(main)/layout.tsx`
- Mover: `web/src/app/(app)/page.tsx` → `web/src/app/(app)/(main)/page.tsx`
- Modificar: `web/src/components/layout/AppShell.tsx` (renderiza el aviso), `web/src/i18n/es.ts`
- Test: `web/src/features/billing/banner.test.ts`, `web/src/features/billing/BlockedScreen.test.tsx`

**Interfaces:**
- Produce:
  - `billingBanner(billing: SessionBilling | null, now: Date): { severity: 'info'|'warning'|'error'; message: string; action: 'activate'|'payment' } | null`.
  - `<BlockedScreen isOwner purgeAt />`.
  - Las páginas de `(app)/(main)` se bloquean si `billing.status === 'expired'`. `/suscripcion` queda fuera del bloqueo.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/billing/banner.test.ts`:

```ts
import { es } from '@/i18n/es'

import { billingBanner } from './banner'

const base = { trial_ends_at: null, purge_scheduled_at: null, limits: { pharmacies: 1, centers: 0, users: 1 } }
const now = new Date('2026-10-10T09:00:00Z')

describe('billingBanner', () => {
  it('cuenta los días de prueba restantes', () => {
    expect(billingBanner({ ...base, status: 'trialing', trial_ends_at: '2026-10-19T18:00:00Z' }, now)).toEqual({
      severity: 'info',
      message: es.banner.trialDays(9),
      action: 'activate',
    })
  })

  it('el último día dice "termina hoy" y avisa en naranja los últimos 3 días', () => {
    expect(billingBanner({ ...base, status: 'trialing', trial_ends_at: '2026-10-10T20:00:00Z' }, now)?.message).toBe(es.banner.trialToday)
    expect(billingBanner({ ...base, status: 'trialing', trial_ends_at: '2026-10-12T20:00:00Z' }, now)?.severity).toBe('warning')
  })

  it('avisa del impago y no muestra nada en activa, cortesía o sin sesión de cliente', () => {
    expect(billingBanner({ ...base, status: 'past_due' }, now)).toEqual({ severity: 'error', message: es.banner.pastDue, action: 'payment' })
    expect(billingBanner({ ...base, status: 'active' }, now)).toBeNull()
    expect(billingBanner({ ...base, status: 'complimentary' }, now)).toBeNull()
    expect(billingBanner(null, now)).toBeNull()
  })
})
```

`web/src/features/billing/BlockedScreen.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'

import { BlockedScreen } from './BlockedScreen'

describe('BlockedScreen', () => {
  it('el Titular ve la fecha de borrado y el botón para activar', () => {
    render(<BlockedScreen isOwner purgeAt="2026-11-09T03:00:00Z" />)

    expect(screen.getByText(es.blocked.ownerBody('09/11/2026'))).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.subscription.activate })).toHaveAttribute('href', '/suscripcion')
  })

  it('el resto de usuarios solo ve que debe avisar al titular', () => {
    render(<BlockedScreen isOwner={false} purgeAt={null} />)

    expect(screen.getByText(es.blocked.memberBody)).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: es.subscription.activate })).toBeNull()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/billing`
Resultado esperado: FAIL con `Failed to resolve import "./banner"`.

- [ ] **Paso 3: Implementar**

Añadir en `es.ts`:

```ts
  banner: {
    trialDays: (days: number) => `Te quedan ${days} ${days === 1 ? 'día' : 'días'} de prueba.`,
    trialToday: 'Tu prueba termina hoy.',
    pastDue: 'No hemos podido cobrar tu suscripción. Actualiza tu método de pago para no perder el acceso.',
    activate: 'Activar',
    updatePayment: 'Actualizar pago',
  },
  blocked: {
    title: 'Tu cuenta está bloqueada',
    ownerBody: (date: string) => `La suscripción no está activa. Si no la activas, todos los datos se borrarán el ${date}.`,
    ownerBodyNoDate: 'La suscripción no está activa. Actívala para recuperar el acceso.',
    memberBody: 'La cuenta de tu farmacia está pendiente de pago. Avisa al titular para que la active.',
  },
```

`web/src/features/billing/banner.ts`:

```ts
import { es } from '@/i18n/es'
import type { SessionBilling } from '@/lib/api/types'

const DAY_MS = 24 * 60 * 60 * 1000
const madridDay = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Madrid', year: 'numeric', month: '2-digit', day: '2-digit' })

/** Días naturales (horario de Madrid) entre hoy y la fecha dada. */
function daysUntil(iso: string, now: Date): number {
  const today = Date.parse(madridDay.format(now))
  const target = Date.parse(madridDay.format(new Date(iso)))

  return Math.round((target - today) / DAY_MS)
}

export type Banner = { severity: 'info' | 'warning' | 'error'; message: string; action: 'activate' | 'payment' }

export function billingBanner(billing: SessionBilling | null, now: Date): Banner | null {
  if (!billing) return null

  if (billing.status === 'past_due') return { severity: 'error', message: es.banner.pastDue, action: 'payment' }

  if (billing.status === 'trialing' && billing.trial_ends_at) {
    const days = Math.max(0, daysUntil(billing.trial_ends_at, now))

    return {
      severity: days <= 3 ? 'warning' : 'info',
      message: days === 0 ? es.banner.trialToday : es.banner.trialDays(days),
      action: 'activate',
    }
  }

  return null
}
```

`BillingBanner.tsx` ('use client'):
- lee `useSession()` y `usePermissions()` y calcula `billingBanner(data?.account.billing ?? null, new Date())`;
- si devuelve algo, renderiza una `Alert` con su `severity`, su mensaje y, si el usuario tiene `billing.manage`, un `Button` (`component={Link}`, `href="/suscripcion"`, color `inherit`) con `es.banner.activate` o `es.banner.updatePayment` según la acción;
- va sin márgenes laterales, justo debajo del `Toolbar` del AppBar.

En `AppShell.tsx`, para la variante `tenant`, renderizar `<BillingBanner />` dentro del `AppBar`, debajo del `Toolbar`. El `mt` del `main` debe ser suficiente: usar un `Toolbar` espaciador dentro de `main` en lugar de `mt: 8`, para que la altura se adapte.

`BlockedScreen.tsx` (sin 'use client', son solo enlaces):
- usa el `ErrorScreen` existente si su API lo permite. Si no, construye un `Stack` centrado con `Typography` h1 `es.blocked.title`;
- **Titular:** `es.blocked.ownerBody(formatDate(purgeAt))`, o `ownerBodyNoDate` si no hay fecha, más un `Button` (`component={Link}`, `href="/suscripcion"`) con `es.subscription.activate`;
- **no Titular:** `es.blocked.memberBody`.

`web/src/app/(app)/(main)/layout.tsx`:

```tsx
import type { ReactNode } from 'react'

import { BlockedScreen } from '@/features/billing/BlockedScreen'
import { requireTenantSession } from '@/lib/auth/session'

export default async function MainLayout({ children }: { children: ReactNode }) {
  const { account } = await requireTenantSession()

  if (account.billing?.status === 'expired') {
    return (
      <BlockedScreen isOwner={account.permissions.includes('billing.manage')} purgeAt={account.billing.purge_scheduled_at} />
    )
  }

  return children
}
```

Mover `(app)/page.tsx` a `(app)/(main)/page.tsx` sin cambios (`git mv`).

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint && pnpm build`
Resultado esperado: todo en verde. El build sigue mostrando `/` y `/suscripcion`.

- [ ] **Paso 5: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): aviso de prueba e impago y pantalla de bloqueo por suscripción

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Plataforma: plan en el alta, estado de cobro y acciones de facturación

**Archivos:**
- Crear:
  - `web/src/features/platform/tenants/billingActions.ts`, `web/src/features/platform/tenants/TenantBillingCard.tsx`
  - `web/src/features/platform/tenants/PurgeDialog.tsx`
- Modificar:
  - `web/src/lib/api/types.ts` (`Tenant` con campos de cobro)
  - `web/src/features/platform/tenants/{schemas.ts,TenantForm.tsx,NewTenantView.tsx,TenantsTable.tsx,TenantDetail.tsx,api.ts}`
  - `web/src/i18n/es.ts`
- Test: `web/src/features/platform/tenants/billingActions.test.ts`, `web/src/features/platform/tenants/schemas.test.ts` (ampliado), `web/src/features/platform/tenants/PurgeDialog.test.tsx`

**Interfaces:**
- Produce:
  - `Tenant` añade `billing_status`, `trial_ends_at`, `billing_blocked_at`, `purge_scheduled_at`, `limits`, `has_stripe_customer` y `stripe_customer_url`.
  - `tenantCreateSchema` añade `plan` y `billing_mode: 'trial'|'complimentary'`. El valor por defecto es `trial` con el plan 1/0/1. `demoToTenantDefaults` rellena `plan.pharmacies` con `demo.num_pharmacies ?? 1`.
  - `availableBillingActions(tenant): BillingAction[]`, con estas reglas:
    - `extendTrial` en `trialing` o `expired`;
    - `makeComplimentary` en todos los estados salvo `complimentary`;
    - `restartTrial` en `complimentary`;
    - `editLimits` en `trialing` o `complimentary`;
    - `postponePurge` y `purge` en `expired`.
  - El hook `useTenantBillingAction(id)` llama a `POST/PUT /platform/tenants/{id}/billing/{…}`.
  - `<PurgeDialog tenantName onConfirm />`: el botón solo se activa cuando el nombre escrito coincide exactamente.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/platform/tenants/billingActions.test.ts`:

```ts
import { availableBillingActions } from './billingActions'

const t = (billing_status: string) => ({ billing_status }) as Parameters<typeof availableBillingActions>[0]

describe('availableBillingActions', () => {
  it.each([
    ['trialing', ['extendTrial', 'makeComplimentary', 'editLimits']],
    ['active', ['makeComplimentary']],
    ['past_due', ['makeComplimentary']],
    ['expired', ['extendTrial', 'makeComplimentary', 'postponePurge', 'purge']],
    ['complimentary', ['restartTrial', 'editLimits']],
  ])('%s → %j', (status, expected) => {
    expect(availableBillingActions(t(status))).toEqual(expected)
  })
})
```

En `schemas.test.ts` (tenants), añadir:

```ts
it('el alta incluye plan y modo de facturación', () => {
  expect(emptyTenantCreate.billing_mode).toBe('trial')
  expect(emptyTenantCreate.plan).toEqual({ pharmacies: 1, centers: 0, users: 1 })
})

it('la demo rellena el número de farmacias', () => {
  expect(demoToTenantDefaults({ ...demo, num_pharmacies: 3 }).plan.pharmacies).toBe(3)
})
```

(Reutilizar el objeto `demo` de la prueba existente, extrayéndolo a una constante del archivo si hace falta.)

`web/src/features/platform/tenants/PurgeDialog.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { PurgeDialog } from './PurgeDialog'

it('solo permite borrar escribiendo el nombre exacto', async () => {
  const onConfirm = vi.fn()
  render(<PurgeDialog open tenantName="Farmacia Sol" loading={false} onClose={vi.fn()} onConfirm={onConfirm} />)
  const confirm = screen.getByRole('button', { name: es.platform.billing.purgeConfirm })

  await userEvent.type(screen.getByLabelText(es.platform.billing.purgeTypeName), 'farmacia sol')
  expect(confirm).toBeDisabled()

  await userEvent.clear(screen.getByLabelText(es.platform.billing.purgeTypeName))
  await userEvent.type(screen.getByLabelText(es.platform.billing.purgeTypeName), 'Farmacia Sol')
  await userEvent.click(confirm)
  expect(onConfirm).toHaveBeenCalledWith('Farmacia Sol')
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/platform/tenants`
Resultado esperado: FAIL con `Failed to resolve import "./billingActions"`.

- [ ] **Paso 3: Implementar**

Añadir en `es.ts`, dentro de `platform`:

```ts
    billing: {
      title: 'Suscripción',
      status: 'Estado de cobro',
      mode: 'Tipo de alta',
      modes: { trial: 'Prueba de 15 días', complimentary: 'Cortesía (sin cobro)' },
      plan: 'Plan',
      trialEnds: 'Fin de la prueba',
      purgeAt: 'Borrado programado',
      openInStripe: 'Ver en Stripe',
      limits: 'Límites',
      actions: {
        extendTrial: 'Ampliar prueba',
        makeComplimentary: 'Marcar como cortesía',
        restartTrial: 'Quitar cortesía (nueva prueba)',
        editLimits: 'Editar límites',
        postponePurge: 'Posponer borrado',
        purge: 'Borrar ahora',
      },
      days: 'Días',
      done: 'Suscripción del cliente actualizada.',
      purgeTitle: 'Borrar definitivamente',
      purgeWarning: 'Se borrarán todos los datos del cliente y no se podrán recuperar.',
      purgeTypeName: 'Escribe el nombre del cliente para confirmar',
      purgeConfirm: 'Borrar definitivamente',
      purged: 'Cliente borrado.',
    },
```

En `types.ts`, ampliar `Tenant` con:

```ts
  billing_status: BillingStatus
  trial_ends_at: string | null
  billing_blocked_at: string | null
  purge_scheduled_at: string | null
  limits: PlanQuantities
  has_stripe_customer: boolean
  stripe_customer_url: string | null
```

`billingActions.ts`:

```ts
import type { Tenant } from '@/lib/api/types'

export type BillingAction = 'extendTrial' | 'makeComplimentary' | 'restartTrial' | 'editLimits' | 'postponePurge' | 'purge'

const RULES: Record<BillingAction, readonly Tenant['billing_status'][]> = {
  extendTrial: ['trialing', 'expired'],
  makeComplimentary: ['trialing', 'active', 'past_due', 'expired'],
  restartTrial: ['complimentary'],
  editLimits: ['trialing', 'complimentary'],
  postponePurge: ['expired'],
  purge: ['expired'],
}

const ORDER: BillingAction[] = ['extendTrial', 'makeComplimentary', 'restartTrial', 'editLimits', 'postponePurge', 'purge']

export function availableBillingActions(tenant: Pick<Tenant, 'billing_status'>): BillingAction[] {
  return ORDER.filter(action => RULES[action].includes(tenant.billing_status))
}

export const BILLING_ENDPOINTS: Record<BillingAction, { method: 'post' | 'put'; path: string }> = {
  extendTrial: { method: 'post', path: 'extend-trial' },
  makeComplimentary: { method: 'post', path: 'complimentary' },
  restartTrial: { method: 'post', path: 'restart-trial' },
  editLimits: { method: 'put', path: 'limits' },
  postponePurge: { method: 'post', path: 'postpone-purge' },
  purge: { method: 'post', path: 'purge' },
}
```

En `tenants/api.ts` añadir:

```ts
export function useTenantBillingAction(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async ({ action, body }: { action: BillingAction; body?: object }) => {
      const { method, path } = BILLING_ENDPOINTS[action]
      const response = await api[method]<{ data: Tenant } | ''>(`/platform/tenants/${id}/billing/${path}`, body ?? {})

      return action === 'purge' ? null : (response.data as { data: Tenant }).data
    },
    onSuccess: tenant => {
      if (tenant) queryClient.setQueryData(tenantKeys.detail(id), tenant)
      void queryClient.invalidateQueries({ queryKey: tenantKeys.all })
    },
  })
}
```

Esquemas de alta (`schemas.ts`):
- añadir a `tenantCreateSchema` los campos `plan: z.object({ pharmacies: z.number().int().min(1), centers: z.number().int().min(0), users: z.number().int().min(1) })` y `billing_mode: z.enum(['trial', 'complimentary'])`;
- en `emptyTenantCreate`, `plan: { pharmacies: 1, centers: 0, users: 1 }` y `billing_mode: 'trial'`;
- en `demoToTenantDefaults`, `plan: { pharmacies: demo.num_pharmacies ?? 1, centers: 0, users: 1 }` y `billing_mode: 'trial'`;
- añadir `'plan.pharmacies'`, `'plan.centers'`, `'plan.users'` y `'billing_mode'` a `TENANT_CREATE_FIELDS`.

`TenantForm.tsx`: nueva tarjeta "Plan" (`es.platform.billing.plan`) con:
- `<Controller name="plan">` que renderiza `PlanSelector`, usando `usePricing()` para mostrar el precio de referencia;
- `<Controller name="billing_mode">` que renderiza un `TextField select` con las dos opciones de `es.platform.billing.modes`.

`TenantsTable.tsx`:
- columna nueva "Estado de cobro" con un `StatusChip` (colores: `trialing` info, `active` success, `past_due` warning, `expired` error, `complimentary` default; etiquetas de `es.billing.status`), que no se puede ordenar;
- columna "Fin de la prueba" con `formatDate`, que sí se puede ordenar (`trial_ends_at`);
- un filtro `select` adicional `filter[billing_status]` con la misma pauta que el de estado, incluida la vuelta a la página 0;
- añadir `billingStatus` a los parámetros y a la clave de `useTenants`, enviado como `'filter[billing_status]'`.

`TenantBillingCard.tsx` (se usa en `TenantDetail` debajo de la ficha):
- muestra el estado de cobro, el fin de la prueba, el borrado programado, los límites y el enlace "Ver en Stripe" (`stripe_customer_url`, `target="_blank"`, `rel="noopener noreferrer"`), solo si existe;
- muestra los botones de `availableBillingActions(tenant)`:
  - `extendTrial` y `postponePurge` abren un `Dialog` con un campo "Días" (1–90, `type="number"`);
  - `makeComplimentary` y `editLimits` abren un `Dialog` con `PlanSelector`, cuyo plan inicial son los límites actuales;
  - `restartTrial` abre un `ConfirmDialog`;
  - `purge` abre `PurgeDialog`. Al confirmar, `router.push('/platform/tenants')` y el aviso `purged`;
- muestra los errores de la API con notistack (`toApiError(e).message`) y los éxitos con el aviso `done`.

`PurgeDialog.tsx`:

```tsx
'use client'

import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, TextField } from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'

const b = es.platform.billing

type Props = { open: boolean; tenantName: string; loading: boolean; onClose: () => void; onConfirm: (name: string) => void }

export function PurgeDialog({ open, tenantName, loading, onClose, onConfirm }: Props) {
  const [typed, setTyped] = useState('')

  return (
    <Dialog open={open} onClose={loading ? undefined : onClose} maxWidth="xs" fullWidth>
      <DialogTitle>{b.purgeTitle}</DialogTitle>
      <DialogContent>
        <Alert severity="error" sx={{ mb: 2 }}>
          {b.purgeWarning}
        </Alert>
        <TextField id="purge-name" label={b.purgeTypeName} value={typed} onChange={e => setTyped(e.target.value)} autoComplete="off" />
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button color="error" variant="contained" disabled={loading || typed !== tenantName} onClick={() => onConfirm(typed)}>
          {b.purgeConfirm}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint && pnpm format:check && pnpm build`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Commit**

```bash
cd .. && git add web && git commit -m "feat(web): plan y facturación de clientes en la plataforma

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Documentación y verificación de extremo a extremo

**Archivos:**
- Modificar: `CLAUDE.md` (sección de la web), `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

- [ ] **Paso 1: CLAUDE.md**

En "Reglas de la web", añadir:

```markdown
- Sesión: el callback `jwt` refresca `account` contra `/auth/me` cada 5 min (`REFRESH_INTERVAL_MS`) y con `useSession().update()`; un 401 anula la sesión. Tras cambios de cobro o permisos, llamar a `update()`.
- Suscripción: `account.billing` en la sesión. Las páginas bloqueables viven en `(app)/(main)`; `/suscripcion` queda fuera del bloqueo. Un 402 `SUBSCRIPTION_REQUIRED` refresca la sesión y la ruta.
- El cálculo de precio (`features/billing/calculator.ts`) es copia exacta de `PlanCalculator` de la API: cambiar ambos a la vez.
```

- [ ] **Paso 2: Pendientes**

En el archivo de pendientes, quitar del hito 3 el punto "Refrescar la sesión con `/auth/me`…" porque ya está hecho, y añadir al hito 7 (despliegue):

```markdown
- **Revisión legal obligatoria** de `web/src/content/legal.ts` (condiciones y privacidad) y datos del responsable antes de abrir el registro público.
- Verifactu / facturación española: decidir con el gestor si las facturas de Stripe bastan o se integra un programa homologado.
- Configurar en producción: precios y Tax Rate de Stripe, Customer Portal (sin cambio de plan), endpoint de webhook y `STRIPE_WEBHOOK_SECRET`, `schedule:work`/cron para los comandos de cobro.
```

- [ ] **Paso 3: Verificación de extremo a extremo (sin Stripe real)**

Con la API en el puerto 8001 (`php artisan serve --port=8001`) y la web (`NEXT_PUBLIC_API_URL=http://localhost:8001/api pnpm dev`):

1. En `/registro`, recorrer los tres pasos. Con las claves de Stripe vacías, `pricing` da 503: la página muestra el aviso y deja continuar.
2. Crear la cuenta, sacar el enlace de contraseña del log (`php artisan queue:work --stop-when-empty`), crear la contraseña y entrar.
3. Se ve el aviso "Te quedan 15 días de prueba", y el menú tiene "Mi suscripción" con el uso 1/N.
4. Caducar la cuenta a mano con `php artisan tinker` (`Tenant::first()->forceFill(['trial_ends_at' => now()->subMinute()])->save()`) y luego `php artisan gesfar:expire-trials`. Pasados 5 minutos, o al cerrar sesión y volver a entrar, aparece la pantalla de bloqueo y `/suscripcion` sigue accesible.
5. Como Super-administrador, en la ficha del cliente: "Ampliar prueba" 7 días, "Marcar como cortesía", "Editar límites", y "Borrar ahora" con el nombre exacto, que lleva a la lista.

Con claves de Stripe en modo test, seguir además `docs/superpowers/runbooks/stripe-modo-test.md`.

Si algún punto falla, se corrige antes del commit siguiendo superpowers:systematic-debugging.

- [ ] **Paso 4: Comprobación final y commit**

```bash
pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add CLAUDE.md docs web && git commit -m "docs: reglas de suscripción en la web y pendientes de despliegue

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```
