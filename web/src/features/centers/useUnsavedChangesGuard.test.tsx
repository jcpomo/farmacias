import { fireEvent, render, screen } from '@testing-library/react'

import { useUnsavedChangesGuard } from './useUnsavedChangesGuard'

const onLinkClick = vi.fn()

function Page({ active }: { active: boolean }) {
  useUnsavedChangesGuard(active, '¿Salir?')

  // El `preventDefault` evita que jsdom intente navegar cuando el enlace sí sigue adelante.
  return (
    <div
      onClick={event => {
        event.preventDefault()
        onLinkClick()
      }}
    >
      <a href="/otra">Otra página</a>
      <a href="/otra" target="_blank">
        Nueva pestaña
      </a>
    </div>
  )
}

describe('useUnsavedChangesGuard', () => {
  beforeEach(() => vi.clearAllMocks())
  afterEach(() => vi.restoreAllMocks())

  it('con cambios pide confirmación antes de seguir un enlace y lo cancela si no se acepta', () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    render(<Page active />)

    const event = fireEvent.click(screen.getByRole('link', { name: 'Otra página' }))

    expect(confirm).toHaveBeenCalledWith('¿Salir?')
    expect(event).toBe(false)
    expect(onLinkClick).not.toHaveBeenCalled()
  })

  it('si se acepta, deja seguir; las pestañas nuevas no preguntan', () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    render(<Page active />)

    fireEvent.click(screen.getByRole('link', { name: 'Nueva pestaña' }))
    expect(confirm).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('link', { name: 'Otra página' }))
    expect(onLinkClick).toHaveBeenCalledTimes(2)
  })

  it('avisa al cerrar o recargar la pestaña, y sin cambios no hace nada', () => {
    const { rerender } = render(<Page active />)
    const leaving = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(leaving)
    expect(leaving.defaultPrevented).toBe(true)

    rerender(<Page active={false} />)
    const confirm = vi.spyOn(window, 'confirm')
    const again = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(again)
    fireEvent.click(screen.getByRole('link', { name: 'Otra página' }))

    expect(again.defaultPrevented).toBe(false)
    expect(confirm).not.toHaveBeenCalled()
  })
})
