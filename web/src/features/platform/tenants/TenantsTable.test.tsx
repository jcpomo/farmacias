import { render, screen } from '@testing-library/react'

import { ApiError } from '@/lib/api/errors'

import { TenantsTable } from './TenantsTable'

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('./api', () => ({
  useTenants: () => ({
    data: undefined,
    isFetching: false,
    error: new ApiError(500, 'SERVER_ERROR', 'Fallo del servidor'),
    refetch: vi.fn(),
  }),
}))

describe('TenantsTable', () => {
  it('muestra el error de la lista con opción de reintentar', () => {
    render(<TenantsTable />)

    expect(screen.getByText('Fallo del servidor')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Reintentar' })).toBeInTheDocument()
  })
})
