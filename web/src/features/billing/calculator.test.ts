import { quote } from './calculator'

const pricing = {
  currency: 'eur',
  tax_percent: 21,
  unit_amounts: { pharmacies: 4900, centers: 2900, users: 990 },
  limits: { pharmacies: { min: 1, max: 50 }, centers: { min: 0, max: 200 }, users: { min: 1, max: 500 } },
}

describe('quote', () => {
  it('coincide con el cálculo de la API', () => {
    const q = quote({ pharmacies: 2, centers: 2, users: 4 }, pricing)

    expect(q.subtotal).toBe(19560)
    expect(q.tax).toBe(4108)
    expect(q.total).toBe(23668)
    expect(q.lines.map(l => l.amount)).toEqual([9800, 5800, 3960])
  })

  it('redondea el IVA igual que la API', () => {
    expect(
      quote(
        { pharmacies: 1, centers: 0, users: 1 },
        { ...pricing, unit_amounts: { pharmacies: 1000, centers: 0, users: 50 } }
      ).tax
    ).toBe(221)
  })
})
