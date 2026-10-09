import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { makeCenter } from '@/test/fixtures'

import { CenterTechnicians } from './CenterTechnicians'

vi.mock('./TechniciansDialog', () => ({
  TechniciansDialog: ({ center }: { center: { id: number } }) => <div role="dialog">{`técnicos:${center.id}`}</div>,
}))

const t = es.centers.technicians

// Solo se monta con `users.view` (lo decide `CenterDetail`; sin él la API no envía técnicos).
describe('CenterTechnicians', () => {
  it('lista los técnicos con enlace a su ficha y abre el diálogo de asignación', async () => {
    render(<CenterTechnicians center={makeCenter()} />)

    expect(screen.getByRole('link', { name: 'Eva Torres' })).toHaveAttribute('href', '/usuarios/3')
    expect(screen.getByText('eva@farmacia.com')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.assign }))
    expect(screen.getByRole('dialog')).toHaveTextContent('técnicos:5')
  })

  it('sin poder editar el centro no deja asignar', () => {
    render(
      <CenterTechnicians
        center={makeCenter({ can: { update: false, delete: false, manage_documents: false, download_report: false } })}
      />
    )

    expect(screen.getByRole('link', { name: 'Eva Torres' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.assign })).not.toBeInTheDocument()
  })

  it('sin técnicos lo dice', () => {
    render(<CenterTechnicians center={makeCenter({ technicians: [] })} />)

    expect(screen.getByText(t.empty)).toBeInTheDocument()
  })
})
