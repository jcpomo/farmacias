import { es } from '@/i18n/es'
import { makeShipment } from '@/test/fixtures'

import {
  carriedCoolers,
  coolersOf,
  deliverSchema,
  departSchema,
  EMPTY_DELIVER,
  EMPTY_DEPART,
  emptyTemperature,
  occurredAtIssue,
  parseTemperature,
  photoProblem,
  reasonSchema,
  returnSchema,
  temperatureSchema,
  toDeliverFormData,
  toDepartBody,
  toReasonBody,
  toReturnBody,
  toTemperatureBody,
} from './actions'

const v = es.shipments.validation
const ROOM_ONLY = { room: true, cold_chain: false }
const BOTH = { room: true, cold_chain: true }

const issuesOf = (result: { success: boolean; error?: { issues: { path: PropertyKey[]; message: string }[] } }) =>
  result.success ? {} : Object.fromEntries((result.error?.issues ?? []).map(i => [i.path.join('.'), i.message]))

describe('temperaturas escritas a mano', () => {
  it('acepta coma o punto, signo y hasta 2 decimales entre -30 y 60', () => {
    expect(parseTemperature('4,5')).toBe(4.5)
    expect(parseTemperature(' -18 ')).toBe(-18)
    expect(parseTemperature('-2,25')).toBe(-2.25)
    expect(parseTemperature('60')).toBe(60)
    expect(parseTemperature('-30')).toBe(-30)
  })

  it('rechaza lo que no es una temperatura válida', () => {
    for (const value of ['', 'abc', '100', '-31', '60.01', '4,555', '--4']) expect(parseTemperature(value)).toBeNull()
  })
})

describe('neveras del albarán', () => {
  it('salen de la ficha', () => {
    const coolers = coolersOf(makeShipment({ has_room_cooler: true, has_cold_chain_cooler: false }))

    expect(coolers).toEqual(ROOM_ONLY)
    expect(carriedCoolers(coolers)).toEqual(['room'])
    expect(carriedCoolers(BOTH)).toEqual(['room', 'cold_chain'])
  })
})

describe('fecha y hora de lo ocurrido', () => {
  it('vacía vale (ahora); no puede ser futura salvo un margen de 5 minutos', () => {
    const now = new Date(2026, 9, 10, 12, 0).getTime()

    expect(occurredAtIssue('', now)).toBeNull()
    expect(occurredAtIssue('2026-10-10T12:04', now)).toBeNull()
    expect(occurredAtIssue('2026-10-10T12:06', now)).toBe(v.future)
    expect(occurredAtIssue('2026-10-10T09:00', now)).toBeNull()
    expect(occurredAtIssue('ayer', now)).toBe(v.dateTime)
  })
})

describe('salida', () => {
  it('pide solo la temperatura de las neveras que lleva', () => {
    expect(issuesOf(departSchema(ROOM_ONLY).safeParse(EMPTY_DEPART))).toEqual({ room_temp: v.temperatureRequired })
    expect(
      issuesOf(departSchema(BOTH).safeParse({ ...EMPTY_DEPART, room_temp: '20', cold_chain_temp: '100' }))
    ).toEqual({ cold_chain_temp: v.temperature })
    expect(departSchema({ room: false, cold_chain: false }).safeParse(EMPTY_DEPART).success).toBe(true)
  })

  it('envía las temperaturas como número y la hora solo si se indica', () => {
    expect(toDepartBody({ ...EMPTY_DEPART, room_temp: '27,5', cold_chain_temp: '3' }, ROOM_ONLY)).toEqual({
      room_temp: 27.5,
    })
    expect(toDepartBody({ occurred_at: '2026-10-10T08:30', room_temp: '20', cold_chain_temp: '4' }, BOTH)).toEqual({
      occurred_at: new Date(2026, 9, 10, 8, 30).toISOString(),
      room_temp: 20,
      cold_chain_temp: 4,
    })
  })
})

describe('entrega', () => {
  const signature = 'data:image/png;base64,iVBORw0KGgo='

  it('exige nombre, firma y las temperaturas de las neveras', () => {
    expect(issuesOf(deliverSchema(ROOM_ONLY).safeParse(EMPTY_DELIVER))).toEqual({
      signer_name: es.validation.required,
      signature: v.signatureRequired,
      room_temp: v.temperatureRequired,
    })
  })

  it('la foto opcional debe ser JPG, PNG o WEBP de 10 MB como máximo', () => {
    const base = { ...EMPTY_DELIVER, signer_name: 'Marta', signature, room_temp: '20' }
    const gif = new File(['x'], 'foto.gif', { type: 'image/gif' })

    expect(issuesOf(deliverSchema(ROOM_ONLY).safeParse({ ...base, photo: gif }))).toEqual({ photo: v.photoType })
    expect(photoProblem(new File(['x'], 'foto.webp', { type: 'image/webp' }))).toBeNull()
    expect(photoProblem({ type: 'image/jpeg', size: 10 * 1024 * 1024 + 1 } as File)).toBe(v.photoSize)
  })

  it('va en multipart con la firma como data URI y la foto como archivo', () => {
    const photo = new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })
    const body = toDeliverFormData(
      { ...EMPTY_DELIVER, signer_name: ' Marta Gil ', signer_id_document: '', signature, room_temp: '21,5', photo },
      ROOM_ONLY
    )

    expect(Object.fromEntries(body.entries())).toEqual({
      signer_name: 'Marta Gil',
      signature,
      room_temp: '21.5',
      photo,
    })
  })
})

describe('motivos', () => {
  it('la fallida exige motivo; la cancelación no', () => {
    expect(issuesOf(reasonSchema(true).safeParse({ reason: ' ' }))).toEqual({ reason: es.validation.required })
    expect(reasonSchema(false).safeParse({ reason: '' }).success).toBe(true)
    expect(issuesOf(reasonSchema(false).safeParse({ reason: 'x'.repeat(501) }))).toEqual({
      reason: es.validation.max(500),
    })
    expect(toReasonBody({ reason: '  ' })).toEqual({})
    expect(toReasonBody({ reason: ' Cerrado ' })).toEqual({ reason: 'Cerrado' })
  })

  it('la devolución lleva motivo y, si se marcan, las líneas devueltas', () => {
    expect(issuesOf(returnSchema.safeParse({ reason: '', returned_item_ids: [] }))).toEqual({
      reason: es.validation.required,
    })
    expect(toReturnBody({ reason: 'Rotura', returned_item_ids: [] })).toEqual({ reason: 'Rotura' })
    expect(toReturnBody({ reason: 'Rotura', returned_item_ids: [5, 6] })).toEqual({
      reason: 'Rotura',
      returned_item_ids: [5, 6],
    })
  })
})

describe('lectura de temperatura', () => {
  it('con una sola nevera la elige; solo admite neveras que lleva', () => {
    expect(emptyTemperature(ROOM_ONLY).cooler_type).toBe('room')
    expect(emptyTemperature(BOTH).cooler_type).toBe('')
    expect(
      issuesOf(
        temperatureSchema(ROOM_ONLY).safeParse({
          ...emptyTemperature(ROOM_ONLY),
          cooler_type: 'cold_chain',
          temp_celsius: '5',
        })
      )
    ).toEqual({ cooler_type: v.cooler })
  })

  it('envía la lectura como número y omite lo vacío', () => {
    expect(toTemperatureBody({ cooler_type: 'room', temp_celsius: '27,5', recorded_at: '', notes: '' })).toEqual({
      cooler_type: 'room',
      temp_celsius: 27.5,
    })
  })
})
