import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeNotification } from '@/test/fixtures'

import { NotificationsPanel } from './NotificationsPanel'

const useLatestNotifications = vi.fn()
const markAll = vi.fn()
const openNotification = vi.fn()
const enqueueSnackbar = vi.fn()
const onClose = vi.fn()
const refetch = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useLatestNotifications: () => useLatestNotifications(),
  useMarkAllNotificationsRead: () => ({ mutateAsync: markAll, isPending: false }),
}))
vi.mock('./useOpenNotification', () => ({ useOpenNotification: () => openNotification }))

const t = es.notifications
const loaded = (data: unknown[]) => ({ data, isPending: false, isError: false, error: null, refetch })

describe('NotificationsPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    // Solo se congela la fecha: userEvent sigue con temporizadores reales.
    vi.useFakeTimers({ now: new Date('2026-10-10T09:00:00Z'), toFake: ['Date'] })
    useLatestNotifications.mockReturnValue(
      loaded([
        makeNotification(),
        makeNotification({
          id: 'leido',
          title: 'Albarán entregado',
          body: 'ALB-2026-0003 · Clínica Sur',
          read_at: '2026-10-09T10:00:00Z',
          created_at: '2026-10-09T09:00:00Z',
        }),
      ])
    )
  })

  afterEach(() => vi.useRealTimers())

  it('pinta título, texto y hora relativa; los no leídos se anuncian como «Sin leer»', () => {
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    expect(screen.getByRole('button', { name: /^Sin leer: Entrega fallida/ })).toBeInTheDocument()
    expect(screen.getByText('ALB-2026-0007 · Residencia Los Olivos')).toBeInTheDocument()
    expect(screen.getByText('hace 5 min')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Albarán entregado/ })).toBeInTheDocument()
    expect(screen.getByText('hace 1 día')).toBeInTheDocument()
  })

  it('al pulsar un aviso lo abre y, si ha navegado, cierra el panel', async () => {
    openNotification.mockReturnValue(true)
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: /Entrega fallida/ }))

    expect(openNotification).toHaveBeenCalledWith(makeNotification())
    expect(onClose).toHaveBeenCalled()
  })

  it('si la url no era una ruta interna (no navega), el panel sigue abierto', async () => {
    openNotification.mockReturnValue(false)
    useLatestNotifications.mockReturnValue(loaded([makeNotification({ url: 'https://otro.sitio/x' })]))
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: /Entrega fallida/ }))

    expect(openNotification).toHaveBeenCalled()
    expect(onClose).not.toHaveBeenCalled()
  })

  it('con el teclado: Tab hasta el aviso y Enter lo abre', async () => {
    openNotification.mockReturnValue(true)
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    screen.getByRole('button', { name: t.markAllRead }).focus()
    await userEvent.tab()
    expect(screen.getByRole('button', { name: /Entrega fallida/ })).toHaveFocus()
    await userEvent.keyboard('{Enter}')

    expect(openNotification).toHaveBeenCalledWith(makeNotification())
  })

  it('«Marcar todos como leídos» llama a la API; si falla, avisa con el mensaje', async () => {
    markAll.mockRejectedValueOnce(new ApiError(0, 'NETWORK_ERROR', 'No hay conexión.'))
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: t.markAllRead }))

    expect(markAll).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith('No hay conexión.', { variant: 'error' })
  })

  it('«Marcar todos como leídos» se desactiva si no hay nada sin leer', () => {
    useLatestNotifications.mockReturnValue(loaded([makeNotification({ read_at: '2026-10-10T08:58:00Z' })]))
    render(<NotificationsPanel unreadCount={0} onClose={onClose} />)

    expect(screen.getByRole('button', { name: t.markAllRead })).toBeDisabled()
  })

  it('«Ver todos» lleva a /notificaciones', () => {
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    expect(screen.getByRole('link', { name: t.seeAll })).toHaveAttribute('href', '/notificaciones')
  })

  it('sin avisos dice «No tienes avisos»', () => {
    useLatestNotifications.mockReturnValue(loaded([]))
    render(<NotificationsPanel unreadCount={0} onClose={onClose} />)

    expect(screen.getByText(t.empty)).toBeInTheDocument()
  })

  it('si falla la carga muestra el error con «Reintentar»', async () => {
    useLatestNotifications.mockReturnValue({
      data: undefined,
      isPending: false,
      isError: true,
      error: new ApiError(500, 'HTTP_ERROR', 'Error del servidor.'),
      refetch,
    })
    render(<NotificationsPanel unreadCount={0} onClose={onClose} />)

    expect(screen.getByText('Error del servidor.')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.retry }))
    expect(refetch).toHaveBeenCalled()
  })

  it('si falla un refresco con avisos ya cargados, los sigue mostrando', () => {
    useLatestNotifications.mockReturnValue({
      ...loaded([makeNotification()]),
      isError: true,
      error: new ApiError(500, 'HTTP_ERROR', 'Error del servidor.'),
    })
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    expect(screen.queryByText('Error del servidor.')).not.toBeInTheDocument()
    expect(screen.getByText(/Entrega fallida/)).toBeInTheDocument()
  })
})
