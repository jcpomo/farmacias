import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { NotificationPreferences, NotificationPreferencesPayload } from '@/lib/api/types'

import { NotificationPreferencesCard } from './NotificationPreferencesCard'

const mutateAsync = vi.fn()
const refetch = vi.fn()
const enqueueSnackbar = vi.fn()

type PreferencesQuery = {
  data: NotificationPreferences | undefined
  isPending: boolean
  isError: boolean
  error: unknown
  refetch: () => unknown
}
type UpdateMutation = {
  mutateAsync: typeof mutateAsync
  isPending: boolean
  variables?: NotificationPreferencesPayload
}

let preferences: PreferencesQuery
let update: UpdateMutation

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useNotificationPreferences: () => preferences,
  useUpdateNotificationPreferences: () => update,
}))

const t = es.notifications.email
const loaded = (data: NotificationPreferences): PreferencesQuery => ({
  data,
  isPending: false,
  isError: false,
  error: null,
  refetch,
})

describe('NotificationPreferencesCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    preferences = loaded({ shipments: true, billing: true, incidents: null })
    update = { mutateAsync, isPending: false }
    mutateAsync.mockResolvedValue({ shipments: true, billing: false, incidents: null })
  })

  it('un Titular ve «Albaranes» y «Facturación», y el texto de la campana y los emails de seguridad', () => {
    render(<NotificationPreferencesCard />)

    expect(screen.getByRole('heading', { name: t.title })).toBeInTheDocument()
    expect(screen.getByText(t.help)).toBeInTheDocument()
    expect(screen.getByRole('switch', { name: t.shipments })).toBeChecked()
    expect(screen.getByRole('switch', { name: t.billing })).toBeChecked()
  })

  it('quien no es Titular (billing null) no ve «Facturación» y su cambio no envía billing', async () => {
    preferences = loaded({ shipments: true, billing: null, incidents: null })
    render(<NotificationPreferencesCard />)

    expect(screen.queryByRole('switch', { name: t.billing })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('switch', { name: t.shipments }))

    expect(mutateAsync.mock.calls[0]?.[0]).toStrictEqual({ shipments: false })
  })

  it('se guarda al cambiar y lo confirma', async () => {
    render(<NotificationPreferencesCard />)

    await userEvent.click(screen.getByRole('switch', { name: t.billing }))

    expect(mutateAsync).toHaveBeenCalledWith({ shipments: true, billing: false })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.saved, { variant: 'success' })
  })

  it('si falla, avisa con el mensaje y el interruptor sigue con el valor guardado', async () => {
    mutateAsync.mockRejectedValueOnce(new ApiError(0, 'NETWORK_ERROR', 'No hay conexión.'))
    render(<NotificationPreferencesCard />)

    await userEvent.click(screen.getByRole('switch', { name: t.shipments }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('No hay conexión.', { variant: 'error' })
    expect(screen.getByRole('switch', { name: t.shipments })).toBeChecked()
  })

  it('mientras se guarda, los interruptores quedan aria-disabled, conservan el foco e ignoran un segundo cambio', async () => {
    mutateAsync.mockReturnValue(new Promise(() => {}))
    const { rerender } = render(<NotificationPreferencesCard />)
    const shipments = screen.getByRole('switch', { name: t.shipments })

    shipments.focus()
    await userEvent.keyboard(' ')
    expect(mutateAsync).toHaveBeenCalledTimes(1)

    update = { mutateAsync, isPending: true, variables: { shipments: false, billing: true } }
    rerender(<NotificationPreferencesCard />)

    expect(shipments).toHaveAttribute('aria-disabled', 'true')
    expect(shipments).not.toBeDisabled()
    expect(shipments).toHaveFocus()
    await userEvent.keyboard(' ')
    await userEvent.click(screen.getByRole('switch', { name: t.billing }))
    expect(mutateAsync).toHaveBeenCalledTimes(1)
  })

  it('si falla un refresco con datos ya cargados, no oculta los interruptores', () => {
    preferences = {
      ...loaded({ shipments: true, billing: true, incidents: null }),
      isError: true,
      error: new Error('x'),
    }
    render(<NotificationPreferencesCard />)

    expect(screen.getByRole('switch', { name: t.shipments })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.retry })).not.toBeInTheDocument()
  })

  it('mientras se guarda, los interruptores muestran el valor que se está guardando', () => {
    update = { mutateAsync, isPending: true, variables: { shipments: false, billing: true } }
    render(<NotificationPreferencesCard />)

    const shipments = screen.getByRole('switch', { name: t.shipments })
    expect(shipments).not.toBeChecked()
    expect(shipments).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByRole('switch', { name: t.billing })).toHaveAttribute('aria-disabled', 'true')
  })

  it('con incidents distinto de null muestra «Incidencias» y su cambio lo envía', async () => {
    preferences = loaded({ shipments: true, billing: null, incidents: true })
    render(<NotificationPreferencesCard />)

    const incidents = screen.getByRole('switch', { name: t.incidents })
    expect(incidents).toBeChecked()
    await userEvent.click(incidents)

    expect(mutateAsync.mock.calls[0]?.[0]).toStrictEqual({ shipments: true, incidents: false })
  })

  it('con incidents null (sin incidents.view) no muestra «Incidencias»', () => {
    render(<NotificationPreferencesCard />)

    expect(screen.queryByRole('switch', { name: t.incidents })).not.toBeInTheDocument()
  })

  it('si no se pueden cargar, muestra el error con «Reintentar»', async () => {
    preferences = {
      data: undefined,
      isPending: false,
      isError: true,
      error: new ApiError(500, 'HTTP_ERROR', 'Error del servidor.'),
      refetch,
    }
    render(<NotificationPreferencesCard />)

    expect(screen.getByText('Error del servidor.')).toBeInTheDocument()
    expect(screen.queryByRole('switch')).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.retry }))
    expect(refetch).toHaveBeenCalled()
  })
})
