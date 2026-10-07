import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'

import { es } from '@/i18n/es'
import type { PlanQuantities } from '@/lib/api/types'

import { PlanSelector } from './PlanSelector'

const pricing = {
  currency: 'eur',
  tax_percent: 21,
  unit_amounts: { pharmacies: 4900, centers: 2900, users: 990 },
  limits: { pharmacies: { min: 1, max: 2 }, centers: { min: 0, max: 200 }, users: { min: 1, max: 500 } },
}

function Harness(props: { minimums?: Partial<PlanQuantities>; withPricing?: boolean }) {
  const [plan, setPlan] = useState<PlanQuantities>({ pharmacies: 1, centers: 0, users: 1 })

  return (
    <PlanSelector
      value={plan}
      onChange={setPlan}
      pricing={props.withPricing === false ? undefined : pricing}
      pricingError={props.withPricing === false ? 'Los precios no están disponibles' : undefined}
      minimums={props.minimums}
    />
  )
}

describe('PlanSelector', () => {
  it('suma y resta respetando los límites y actualiza el total', async () => {
    render(<Harness />)
    const addPharmacy = screen.getByRole('button', { name: es.billing.increase(es.billing.resources.pharmacies) })

    await userEvent.click(addPharmacy)

    expect(screen.getByLabelText(es.billing.resources.pharmacies)).toHaveValue(2)
    expect(addPharmacy).toBeDisabled()
    // 2 × 49,00 + 1 × 9,90 = 107,90; IVA 21 % = 22,66; total 130,56
    expect(screen.getByTestId('plan-total')).toHaveTextContent('130,56')
  })

  it('no baja del uso actual', () => {
    render(<Harness minimums={{ users: 1 }} />)

    expect(screen.getByRole('button', { name: es.billing.decrease(es.billing.resources.users) })).toBeDisabled()
  })

  it('sin precios muestra el aviso y deja elegir cantidades', async () => {
    render(<Harness withPricing={false} />)

    expect(screen.getByText('Los precios no están disponibles')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.billing.increase(es.billing.resources.centers) }))
    expect(screen.getByLabelText(es.billing.resources.centers)).toHaveValue(1)
  })
})
