import { render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { RolesTable } from './RolesTable'

const useRoles = vi.fn()
vi.mock('./api', () => ({ useRoles: () => useRoles() }))

describe('RolesTable', () => {
  it('lista los roles con su número de usuarios y un candado en el protegido', () => {
    useRoles.mockReturnValue({
      data: [
        { id: 1, name: 'Titular', protected: true, users_count: 1, assignable: true },
        { id: 2, name: 'Técnico', protected: false, users_count: 4, assignable: true },
      ],
      isPending: false,
      isError: false,
      error: null,
      refetch: vi.fn(),
    })
    render(<RolesTable />)

    expect(screen.getByRole('link', { name: 'Titular' })).toHaveAttribute('href', '/roles/1')
    expect(screen.getByRole('link', { name: 'Técnico' })).toHaveAttribute('href', '/roles/2')
    expect(screen.getAllByTitle(es.roles.protected)).toHaveLength(1)
    expect(screen.getByRole('row', { name: /Técnico/ })).toHaveTextContent('4')
    expect(screen.getByRole('link', { name: es.roles.new })).toHaveAttribute('href', '/roles/nuevo')
  })

  it('si falla ofrece reintentar', () => {
    useRoles.mockReturnValue({
      data: undefined,
      isPending: false,
      isError: true,
      error: new ApiError(500, 'SERVER_ERROR', 'Fallo'),
      refetch: vi.fn(),
    })
    render(<RolesTable />)

    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
