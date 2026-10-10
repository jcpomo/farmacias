import { es } from '@/i18n/es'
import { makeShipment } from '@/test/fixtures'

import {
  emptyItem,
  emptyShipmentForm,
  isEmptyItem,
  shipmentFormSchema,
  shipmentToForm,
  toShipmentPayload,
  type ShipmentFormValues,
} from './form'

const v = es.shipments.validation

const filled = (overrides: Partial<ShipmentFormValues> = {}): ShipmentFormValues => ({
  ...emptyShipmentForm(10),
  center_id: '5',
  ...overrides,
})

const issues = (values: ShipmentFormValues) => {
  const result = shipmentFormSchema.safeParse(values)

  return result.success
    ? {}
    : Object.fromEntries(result.error.issues.map(issue => [issue.path.join('.'), issue.message]))
}

describe('formulario del albarán', () => {
  it('el alta empieza con la farmacia elegida (si solo hay una) y una fila vacía', () => {
    expect(emptyShipmentForm(10)).toMatchObject({ type: 'residencia', pharmacy_id: '10', center_id: '', driver_id: '' })
    expect(emptyShipmentForm(10).items).toEqual([emptyItem()])
    expect(emptyShipmentForm(null).pharmacy_id).toBe('')
  })

  it('farmacia y centro son obligatorios', () => {
    expect(issues(emptyShipmentForm(null))).toMatchObject({
      pharmacy_id: es.validation.required,
      center_id: es.validation.required,
    })
  })

  it('una fila con cantidad 1 y nada más cuenta como vacía; con otro dato pide el nombre', () => {
    expect(isEmptyItem(emptyItem())).toBe(true)
    expect(isEmptyItem({ ...emptyItem(), quantity: '' })).toBe(true)
    expect(isEmptyItem({ ...emptyItem(), quantity: '3' })).toBe(false)
    expect(isEmptyItem({ ...emptyItem(), requires_cold_chain: true })).toBe(false)

    expect(issues(filled({ items: [emptyItem(), { ...emptyItem(), batch: 'L1' }] }))).toEqual({
      'items.1.name': es.validation.required,
    })
  })

  it('la cantidad es un entero de 1 a 99999', () => {
    const withQuantity = (quantity: string) => filled({ items: [{ ...emptyItem(), name: 'Omeprazol', quantity }] })

    expect(issues(withQuantity('0'))).toEqual({ 'items.0.quantity': v.quantity })
    expect(issues(withQuantity('1,5'))).toEqual({ 'items.0.quantity': v.quantity })
    expect(issues(withQuantity('100000'))).toEqual({ 'items.0.quantity': v.quantity })
    expect(issues(withQuantity('99999'))).toEqual({})
  })

  it('los contadores son enteros de 0 a 999 y vacíos valen 0', () => {
    expect(issues(filled({ num_packages: '1000' }))).toEqual({ num_packages: es.validation.between(0, 999) })
    expect(
      toShipmentPayload(filled({ num_packages: '', num_containers: '4' }), { publish: false }).payload
    ).toMatchObject({ num_packages: 0, num_containers: 4 })
  })

  it('el número de serie de una nevera desmarcada no se valida y viaja como null', () => {
    const values = filled({ has_room_cooler: false, room_cooler_serial: 'x'.repeat(300) })

    expect(issues(values)).toEqual({})
    expect(toShipmentPayload(values, { publish: false }).payload.room_cooler_serial).toBeNull()
    expect(issues(filled({ has_room_cooler: true, room_cooler_serial: 'x'.repeat(101) }))).toEqual({
      room_cooler_serial: es.validation.max(100),
    })
  })

  it('descarta las filas vacías y devuelve la fila del formulario de cada línea enviada', () => {
    const values = filled({
      items: [
        emptyItem(),
        { ...emptyItem(), name: ' Omeprazol ', quantity: '2' },
        emptyItem(),
        { ...emptyItem(), name: 'Insulina', requires_cold_chain: true },
      ],
    })

    const { payload, itemRows } = toShipmentPayload(values, { publish: true })

    expect(payload.items).toEqual([
      {
        name: 'Omeprazol',
        national_code: null,
        quantity: 2,
        batch: null,
        expiry_date: null,
        requires_cold_chain: false,
        notes: null,
      },
      {
        name: 'Insulina',
        national_code: null,
        quantity: 1,
        batch: null,
        expiry_date: null,
        requires_cold_chain: true,
        notes: null,
      },
    ])
    expect(itemRows).toEqual([1, 3])
    expect(payload).toMatchObject({ type: 'residencia', pharmacy_id: 10, center_id: 5, driver_id: null, publish: true })
  })

  it('la edición conserva el id de cada línea y el ISO original si la fecha no se toca', () => {
    const shipment = makeShipment({ scheduled_at: '2026-10-10T08:00:30+00:00' })
    const values = shipmentToForm(shipment)

    expect(values).toMatchObject({ pharmacy_id: '10', center_id: '5', driver_id: '7', room_cooler_serial: 'R-9' })
    expect(values.items[0]).toMatchObject({
      item_id: 5,
      name: 'Omeprazol 20 mg',
      quantity: '2',
      expiry_date: '2027-01-31',
    })

    const { payload } = toShipmentPayload(values, { publish: false, original: shipment })
    expect(payload.scheduled_at).toBe('2026-10-10T08:00:30+00:00')
    expect(payload.items[0]).toMatchObject({ id: 5, name: 'Omeprazol 20 mg', quantity: 2 })
  })

  it('una fecha cambiada se envía en ISO UTC desde la hora local; vacía, null', () => {
    const shipment = makeShipment()
    const changed = { ...shipmentToForm(shipment), scheduled_at: '2026-10-11T09:15' }

    expect(toShipmentPayload(changed, { publish: false, original: shipment }).payload.scheduled_at).toBe(
      new Date(2026, 9, 11, 9, 15).toISOString()
    )
    expect(
      toShipmentPayload({ ...changed, scheduled_at: '' }, { publish: false, original: shipment }).payload.scheduled_at
    ).toBeNull()
    expect(issues(filled({ scheduled_at: '2026-02-31T10:00' }))).toEqual({ scheduled_at: v.dateTime })
  })

  it('un albarán sin líneas se edita con la lista vacía', () => {
    expect(shipmentToForm(makeShipment({ items: [] })).items).toEqual([])
  })
})
