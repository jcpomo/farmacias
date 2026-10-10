import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { NotificationBell } from './NotificationBell'

const useUnreadCount = vi.fn()
const refetch = vi.fn()

vi.mock('./api', () => ({ useUnreadCount: () => useUnreadCount() }))
vi.mock('./NotificationsPanel', () => ({
  NotificationsPanel: ({ unreadCount, onClose }: { unreadCount: number; onClose: () => void }) => (
    <div>
      <p>{`Panel con ${unreadCount}`}</p>
      <button onClick={onClose}>Cerrar panel</button>
    </div>
  ),
}))

const t = es.notifications

describe('NotificationBell', () => {
  beforeEach(() => vi.clearAllMocks())

  it('se anuncia con el número de avisos sin leer y lo pinta en el badge', () => {
    useUnreadCount.mockReturnValue({ data: 3, refetch })
    render(<NotificationBell />)

    const bell = screen.getByRole('button', { name: 'Notificaciones, 3 sin leer' })
    expect(within(bell).getByText('3')).toBeInTheDocument()
  })

  it('a partir de 100 el badge pinta «99+», pero el nombre accesible dice el número real', () => {
    useUnreadCount.mockReturnValue({ data: 150, refetch })
    render(<NotificationBell />)

    const bell = screen.getByRole('button', { name: t.bellAria(150) })
    expect(within(bell).getByText('99+')).toBeInTheDocument()
  })

  it('mientras carga (o si falla) cuenta 0 y no pinta badge', () => {
    useUnreadCount.mockReturnValue({ data: undefined, refetch })
    render(<NotificationBell />)

    const bell = screen.getByRole('button', { name: t.bellAria(0) })
    expect(within(bell).queryByText('0')).not.toBeInTheDocument()
  })

  it('al abrir el panel vuelve a pedir el contador', async () => {
    useUnreadCount.mockReturnValue({ data: 2, refetch })
    render(<NotificationBell />)

    expect(refetch).not.toHaveBeenCalled()
    await userEvent.click(screen.getByRole('button', { name: t.bellAria(2) }))

    expect(refetch).toHaveBeenCalledTimes(1)
  })

  it('abre el panel como diálogo «Notificaciones», se cierra con Escape y devuelve el foco a la campana', async () => {
    useUnreadCount.mockReturnValue({ data: 2, refetch })
    render(<NotificationBell />)
    const bell = screen.getByRole('button', { name: t.bellAria(2) })

    await userEvent.click(bell)

    const dialog = screen.getByRole('dialog', { name: t.title })
    expect(within(dialog).getByText('Panel con 2')).toBeInTheDocument()
    expect(bell).toHaveAttribute('aria-expanded', 'true')

    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(bell).toHaveFocus()
  })

  it('el panel puede cerrarse a sí mismo (al navegar)', async () => {
    useUnreadCount.mockReturnValue({ data: 1, refetch })
    render(<NotificationBell />)

    await userEvent.click(screen.getByRole('button', { name: t.bellAria(1) }))
    await userEvent.click(screen.getByRole('button', { name: 'Cerrar panel' }))

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })
})
