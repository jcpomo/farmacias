import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { AuditLog } from '@/lib/api/types'
import { makeAuditLog } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import type * as ApiModule from './api'
import type { AuditListParams } from './api'
import { AuditTable } from './AuditTable'

const useAuditLogs = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('./api', async importOriginal => ({
  EMPTY_AUDIT_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_AUDIT_FILTERS,
  useAuditLogs: (params: AuditListParams) => useAuditLogs(params),
  useAuditActors: () => ({
    data: [
      { id: 7, name: 'Ana Ruiz', deleted: false },
      { id: 8, name: 'Luis Pérez', deleted: true },
    ],
  }),
}))

const t = es.audit
const lastParams = () => useAuditLogs.mock.calls.at(-1)?.[0] as AuditListParams

function rows(data: AuditLog[]) {
  useAuditLogs.mockReturnValue({
    data: { data, meta: { current_page: 1, per_page: 25, total: data.length, last_page: 1 } },
    isFetching: false,
    error: null,
    refetch: vi.fn(),
  })
}

describe('AuditTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    rows([makeAuditLog()])
  })

  it('pinta fecha, usuario, acción y ficha enlazada; siempre de la más reciente a la más antigua', () => {
    render(<AuditTable />)

    expect(screen.getByRole('heading', { level: 1, name: t.title })).toBeInTheDocument()
    expect(screen.getByText('13/10/2026, 10:15')).toBeInTheDocument()
    expect(screen.getByText('Ana Ruiz')).toBeInTheDocument()
    expect(screen.getByText('Albarán en ruta')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'ALB-2026-0007' })).toHaveAttribute('href', '/albaranes/12')
    expect(screen.getByText(t.subjectTypes.shipment)).toBeInTheDocument()
    expect(lastParams().sort).toBe('-created_at')
    expect(
      screen
        .getAllByRole('columnheader')
        .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
    ).toHaveLength(0)
  })

  it('«Ver detalle» despliega en la fila los cambios y la IP, y se vuelve a plegar', async () => {
    rows([
      makeAuditLog({
        changes: [
          { field: 'status', label: 'Estado', old: 'Pendiente', new: 'En ruta' },
          { field: 'phone', label: 'Teléfono', redacted: true },
          { field: 'permissions', label: 'Permisos', added: ['Ver albaranes'], removed: ['Ver centros'] },
        ],
      }),
    ])
    render(<AuditTable />)

    const button = screen.getByRole('button', { name: t.detailAria('Albarán en ruta', 'ALB-2026-0007') })
    expect(button).toHaveTextContent(t.showDetail)
    expect(button).toHaveAttribute('aria-expanded', 'false')
    expect(button).not.toHaveAttribute('aria-controls')
    expect(screen.queryByText('Estado: Pendiente → En ruta')).not.toBeInTheDocument()

    await userEvent.click(button)

    expect(button).toHaveTextContent(t.hideDetail)
    expect(button).toHaveAttribute('aria-expanded', 'true')
    const detail = screen.getByRole('list')
    expect(button).toHaveAttribute('aria-controls', detail.id)
    expect(within(detail).getByText('Estado: Pendiente → En ruta')).toBeInTheDocument()
    expect(within(detail).getByText('Teléfono: cambiado')).toBeInTheDocument()
    expect(within(detail).getByText('Permisos: +Ver albaranes, −Ver centros')).toBeInTheDocument()
    expect(within(detail).getByText('IP: 203.0.113.5')).toBeInTheDocument()

    await userEvent.click(button)
    expect(screen.queryByText('Estado: Pendiente → En ruta')).not.toBeInTheDocument()
  })

  it('un acceso no enlaza; sin usuario muestra el nombre que envía la API; sin cambios ni IP no hay detalle', () => {
    rows([
      makeAuditLog({
        id: 31,
        event: 'auth.login_failed',
        event_label: 'Inicio de sesión fallido',
        actor: { id: null, name: 'Desconocido' },
        subject: { type: 'auth', id: 7, label: 'Ana Ruiz' },
        changes: [],
        ip: null,
      }),
    ])
    render(<AuditTable />)

    expect(screen.queryByRole('link', { name: 'Ana Ruiz' })).not.toBeInTheDocument()
    expect(screen.getByText('Ana Ruiz')).toBeInTheDocument()
    expect(screen.getByText('Desconocido')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /^Detalle:/ })).not.toBeInTheDocument()
  })

  it('un login con IP y sin cambios despliega «Sin cambios registrados» y la IP', async () => {
    rows([makeAuditLog({ subject: { type: 'auth', id: 7, label: 'Ana Ruiz' }, changes: [] })])
    render(<AuditTable />)

    await userEvent.click(screen.getByRole('button', { name: t.detailAria('Albarán en ruta', 'Ana Ruiz') }))

    expect(screen.getByText(t.noChanges)).toBeInTheDocument()
    expect(screen.getByText('IP: 203.0.113.5')).toBeInTheDocument()
  })

  it('filtra por usuario (los borrados con «(eliminado)»), tipo de ficha y fechas, y vuelve a la primera página', async () => {
    render(<AuditTable />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.filters.actor) }))
    expect(screen.getByRole('option', { name: 'Luis Pérez (eliminado)' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('option', { name: 'Luis Pérez (eliminado)' }))
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.filters.subjectType) }))
    await userEvent.click(screen.getByRole('option', { name: t.subjectTypes.role }))
    fireEvent.change(screen.getByLabelText(t.filters.dateFrom), { target: { value: '2026-10-01' } })
    fireEvent.change(screen.getByLabelText(t.filters.dateTo), { target: { value: '2026-10-31' } })

    expect(lastParams()).toMatchObject({
      page: 1,
      filters: { actor_id: '8', subject_type: 'role', from: '2026-10-01', to: '2026-10-31' },
    })
  })

  it('una fecha «desde» posterior al «hasta» suelta el «hasta»', () => {
    render(<AuditTable />)

    fireEvent.change(screen.getByLabelText(t.filters.dateTo), { target: { value: '2026-10-05' } })
    fireEvent.change(screen.getByLabelText(t.filters.dateFrom), { target: { value: '2026-10-10' } })

    expect(lastParams().filters).toMatchObject({ from: '2026-10-10', to: '' })
  })
})
