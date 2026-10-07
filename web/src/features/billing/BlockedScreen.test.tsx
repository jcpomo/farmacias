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
