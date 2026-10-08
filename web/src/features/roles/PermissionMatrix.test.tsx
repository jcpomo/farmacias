import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'

import { es } from '@/i18n/es'
import type { PermissionModule } from '@/lib/api/types'

import { PermissionMatrix } from './PermissionMatrix'

const catalog: PermissionModule[] = [
  {
    module: 'pharmacies',
    label: 'Farmacias',
    permissions: [
      { name: 'pharmacies.view', label: 'Ver farmacias', restriction: false },
      { name: 'pharmacies.create', label: 'Crear farmacias', restriction: false },
    ],
  },
  {
    module: 'centers',
    label: 'Centros',
    permissions: [
      { name: 'centers.view', label: 'Ver centros', restriction: false },
      { name: 'centers.view_assigned_only', label: 'Solo centros asignados', restriction: true },
    ],
  },
]

const changes: string[][] = []

function Harness({ initial, disabled }: { initial: string[]; disabled?: boolean }) {
  const [value, setValue] = useState(initial)

  return (
    <PermissionMatrix
      catalog={catalog}
      value={value}
      disabled={disabled}
      onChange={next => {
        changes.push(next)
        setValue(next)
      }}
    />
  )
}

describe('PermissionMatrix', () => {
  beforeEach(() => {
    changes.length = 0
  })

  it('pinta una tarjeta por módulo con sus casillas y las restricciones como «Solo asignados»', () => {
    render(<Harness initial={['pharmacies.view']} />)

    expect(screen.getByText('Farmacias')).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Ver farmacias' })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: 'Crear farmacias' })).not.toBeChecked()
    expect(screen.getByText(es.roles.restrictions)).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: es.roles.selectAll('Farmacias') })).toHaveAttribute(
      'data-indeterminate',
      'true'
    )
  })

  it('«marcar todo» marca los permisos del módulo pero no la restricción', async () => {
    render(<Harness initial={[]} />)

    await userEvent.click(screen.getByRole('checkbox', { name: es.roles.selectAll('Centros') }))

    expect(changes.at(-1)).toEqual(['centers.view'])
    expect(screen.getByRole('checkbox', { name: 'Solo centros asignados' })).not.toBeChecked()
  })

  it('marca un permiso suelto', async () => {
    render(<Harness initial={['pharmacies.view']} />)

    await userEvent.click(screen.getByRole('checkbox', { name: 'Crear farmacias' }))

    expect(changes.at(-1)).toEqual(['pharmacies.view', 'pharmacies.create'])
    expect(screen.getByRole('checkbox', { name: es.roles.selectAll('Farmacias') })).toBeChecked()
  })

  it('en solo lectura todas las casillas están desactivadas', () => {
    render(<Harness initial={['pharmacies.view']} disabled />)

    for (const checkbox of screen.getAllByRole('checkbox')) expect(checkbox).toBeDisabled()
  })
})
