import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { ErrorScreen } from './ErrorScreen'

describe('ErrorScreen', () => {
  it('muestra el título, el texto y el enlace al inicio', () => {
    render(<ErrorScreen title={es.errors.notFoundTitle} body={es.errors.notFoundBody} />)

    expect(screen.getByRole('heading', { name: es.errors.notFoundTitle })).toBeInTheDocument()
    expect(screen.getByText(es.errors.notFoundBody)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.common.backHome })).toHaveAttribute('href', '/')
    expect(screen.queryByRole('button', { name: es.common.retry })).not.toBeInTheDocument()
  })

  it('ofrece reintentar cuando se indica', async () => {
    const onRetry = vi.fn()
    render(<ErrorScreen title={es.errors.unexpectedTitle} body={es.errors.generic} onRetry={onRetry} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.retry }))

    expect(onRetry).toHaveBeenCalledOnce()
  })
})
