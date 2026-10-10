import { render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { makeShipment, NO_SHIPMENT_ABILITIES } from '@/test/fixtures'

import { ShipmentEditView } from './ShipmentEditView'

let shipment: Shipment = makeShipment()

vi.mock('./api', () => ({
  useShipment: () => ({ data: shipment, isPending: false, error: null, refetch: vi.fn() }),
}))
vi.mock('./ShipmentForm', () => ({
  ShipmentForm: ({ defaultValues }: { defaultValues: { center_id: string } }) => (
    <div>{`form:${defaultValues.center_id}`}</div>
  ),
}))

const t = es.shipments

describe('ShipmentEditView', () => {
  it('rellena el formulario con el albarán', () => {
    shipment = makeShipment()
    render(<ShipmentEditView id={12} pharmacies={[{ id: 10, name: 'Farmacia Centro' }]} />)

    expect(screen.getByRole('heading', { name: t.editTitle('ALB-2026-0007') })).toBeInTheDocument()
    expect(screen.getByText('form:5')).toBeInTheDocument()
  })

  it('si ya no se puede editar lo dice y enlaza a la ficha', () => {
    shipment = makeShipment({ status: 'in_transit', abilities: { ...NO_SHIPMENT_ABILITIES, deliver: true } })
    render(<ShipmentEditView id={12} pharmacies={[]} />)

    expect(screen.getByText(t.notEditable)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.backToDetail })).toHaveAttribute('href', '/albaranes/12')
    expect(screen.queryByText('form:5')).not.toBeInTheDocument()
  })
})
