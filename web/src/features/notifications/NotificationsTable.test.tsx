import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { AppNotification } from '@/lib/api/types'
import { makeNotification } from '@/test/fixtures'

import type * as ApiModule from './api'
import type { NotificationListParams } from './api'
import { NotificationsTable } from './NotificationsTable'

const useNotifications = vi.fn()
const markRead = vi.fn()
const markReadSilently = vi.fn()
const remove = vi.fn()
const openNotification = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./useOpenNotification', () => ({ useOpenNotification: () => openNotification }))
vi.mock('./api', async importOriginal => ({
  EMPTY_NOTIFICATION_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_NOTIFICATION_FILTERS,
  useNotifications: (params: NotificationListParams) => useNotifications(params),
  useMarkNotificationRead: () => ({ mutateAsync: markRead, mutate: markReadSilently, isPending: false }),
  useDeleteNotification: () => ({ mutateAsync: remove, isPending: false }),
}))

const t = es.notifications
const lastParams = () => useNotifications.mock.calls.at(-1)?.[0] as NotificationListParams

function pageOf(rows: AppNotification[], total = rows.length) {
  return {
    data: { data: rows, meta: { current_page: 1, per_page: 25, total, last_page: Math.max(1, Math.ceil(total / 25)) } },
    isFetching: false,
    error: null,
    refetch: vi.fn(),
  }
}

const READ = makeNotification({
  id: 'leido',
  title: 'Albarán entregado',
  body: 'ALB-2026-0003 · Clínica Sur',
  url: '/albaranes/3',
  read_at: '2026-10-10T08:00:00Z',
})

describe('NotificationsTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useNotifications.mockReturnValue(pageOf([makeNotification(), READ]))
    markRead.mockResolvedValue(makeNotification({ read_at: '2026-10-10T09:00:00Z' }))
    remove.mockResolvedValue(undefined)
  })

  it('pinta cada aviso con enlace a su ruta, texto, estado y acciones; empieza sin filtro', () => {
    render(<NotificationsTable />)

    expect(screen.getByRole('heading', { level: 1, name: t.title })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Entrega fallida' })).toHaveAttribute('href', '/albaranes/12')
    expect(screen.getByText('ALB-2026-0007 · Residencia Los Olivos')).toBeInTheDocument()
    expect(screen.getByText(t.unread)).toBeInTheDocument()
    expect(screen.getByText(t.read)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.markReadAria('Entrega fallida') })).toBeInTheDocument()
    // Uno ya leído no ofrece «Marcar como leído».
    expect(screen.queryByRole('button', { name: t.markReadAria('Albarán entregado') })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.deleteAria('Albarán entregado') })).toBeInTheDocument()
    expect(lastParams()).toMatchObject({ page: 1, filters: { unread: '' } })
  })

  it('«Solo no leídos» filtra y vuelve a la primera página', async () => {
    render(<NotificationsTable />)

    await userEvent.click(screen.getByRole('switch', { name: t.onlyUnread }))

    expect(lastParams()).toMatchObject({ page: 1, filters: { unread: 'true' } })
  })

  it('una url que no es interna se pinta sin enlace', () => {
    useNotifications.mockReturnValue(pageOf([makeNotification({ url: 'https://otro.sitio/x' })]))
    render(<NotificationsTable />)

    expect(screen.getByText('Entrega fallida')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Entrega fallida' })).not.toBeInTheDocument()
  })

  it('el enlace del título marca como leído un aviso sin leer', () => {
    render(<NotificationsTable />)

    // jsdom no implementa la navegación: se cancela el clic por defecto en captura (el enlace detiene la propagación).
    const cancelNavigation = (event: Event) => event.preventDefault()
    document.addEventListener('click', cancelNavigation, true)
    try {
      fireEvent.click(screen.getByRole('link', { name: 'Entrega fallida' }))
    } finally {
      document.removeEventListener('click', cancelNavigation, true)
    }

    expect(markReadSilently).toHaveBeenCalledWith(makeNotification().id)
  })

  it('el clic en la fila abre el aviso', async () => {
    render(<NotificationsTable />)

    await userEvent.click(screen.getByText('ALB-2026-0007 · Residencia Los Olivos'))

    expect(openNotification).toHaveBeenCalledWith(makeNotification())
  })

  it('«Marcar como leído» llama a la API sin abrir el aviso', async () => {
    render(<NotificationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.markReadAria('Entrega fallida') }))

    expect(markRead).toHaveBeenCalledWith(makeNotification().id)
    expect(openNotification).not.toHaveBeenCalled()
  })

  it('«Borrar» borra y lo confirma; si la API falla, avisa con su mensaje', async () => {
    render(<NotificationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('Albarán entregado') }))
    expect(remove).toHaveBeenCalledWith('leido')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted, { variant: 'success' })

    remove.mockRejectedValueOnce(new ApiError(404, 'NOT_FOUND', 'No encontrado.'))
    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('Entrega fallida') }))
    expect(enqueueSnackbar).toHaveBeenCalledWith('No encontrado.', { variant: 'error' })
  })

  it('borrar el único aviso de la página 2 vuelve a la página 1', async () => {
    useNotifications.mockReturnValue(pageOf([makeNotification(), READ], 26))
    render(<NotificationsTable />)
    useNotifications.mockReturnValue(pageOf([READ], 26))
    await userEvent.click(screen.getByRole('button', { name: 'Go to next page' }))
    expect(lastParams().page).toBe(2)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('Albarán entregado') }))

    await waitFor(() => expect(lastParams().page).toBe(1))
  })

  it('con «Solo no leídos», marcar como leído el único de la página 2 vuelve a la 1; sin el filtro, no', async () => {
    useNotifications.mockReturnValue(pageOf([makeNotification(), READ], 26))
    render(<NotificationsTable />)
    await userEvent.click(screen.getByRole('button', { name: 'Go to next page' }))

    useNotifications.mockReturnValue(pageOf([makeNotification()], 26))
    await userEvent.click(screen.getByRole('button', { name: t.markReadAria('Entrega fallida') }))
    expect(lastParams().page).toBe(2)

    await userEvent.click(screen.getByRole('switch', { name: t.onlyUnread }))
    await userEvent.click(screen.getByRole('button', { name: 'Go to next page' }))
    expect(lastParams()).toMatchObject({ page: 2, filters: { unread: 'true' } })

    await userEvent.click(screen.getByRole('button', { name: t.markReadAria('Entrega fallida') }))

    await waitFor(() => expect(lastParams().page).toBe(1))
  })
})
