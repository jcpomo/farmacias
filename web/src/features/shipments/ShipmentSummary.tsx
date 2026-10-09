import { Card, CardContent, Grid, Stack, Typography } from '@mui/material'

import { DetailItem } from '@/components/data/DetailItem'
import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { closingReason } from './summary'

const t = es.shipments
const s = t.summary
const f = t.fields

type Pair = [string, string]

const yesNo = (value: boolean) => (value ? es.common.yes : es.common.no)
const text = (value: string | null | undefined) => value || es.common.empty
const cooler = (carried: boolean, serial: string | null) =>
  !carried ? es.common.no : serial ? s.withSerial(serial) : es.common.yes

function Block({ title, items }: { title: string; items: Pair[] }) {
  return (
    <Card>
      <CardContent>
        <Typography variant="h3" component="h2" mb={2}>
          {title}
        </Typography>
        <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
          {items.map(([label, value]) => (
            <DetailItem key={label} label={label} value={value} />
          ))}
        </Grid>
      </CardContent>
    </Card>
  )
}

/** Pestaña «Resumen»: destino, conductor, tiempos, carga, neveras y notas (spec §4). */
export function ShipmentSummary({ shipment }: { shipment: Shipment }) {
  const address = [shipment.center?.address, shipment.center?.city].filter(Boolean).join(', ')
  const reason = closingReason(shipment)
  const email = shipment.driver?.email

  const destination: Pair[] = [
    [s.center, shipment.center?.name ?? t.noCenter],
    [s.address, text(address)],
    [s.pharmacy, shipment.pharmacy.name],
    [s.driver, shipment.driver?.name ?? t.noDriver],
    ...(email ? [[s.driverEmail, email] satisfies Pair] : []),
  ]
  const times: Pair[] = [
    [s.scheduledAt, formatDateTime(shipment.scheduled_at)],
    [s.departedAt, formatDateTime(shipment.departed_at)],
    [s.arrivedAt, formatDateTime(shipment.arrived_at)],
    [s.completedAt, formatDateTime(shipment.completed_at)],
    [s.createdBy, shipment.created_by?.name ?? es.common.empty],
  ]
  const load: Pair[] = [
    [f.num_packages, String(shipment.num_packages)],
    [f.num_containers, String(shipment.num_containers)],
    [f.container_serials, text(shipment.container_serials)],
    [f.has_food_box, yesNo(shipment.has_food_box)],
    [f.has_diapers, yesNo(shipment.has_diapers)],
    [f.other_products, text(shipment.other_products)],
    [f.documentation_included, yesNo(shipment.documentation_included)],
    [f.has_room_cooler, cooler(shipment.has_room_cooler, shipment.room_cooler_serial)],
    [f.has_cold_chain_cooler, cooler(shipment.has_cold_chain_cooler, shipment.cold_chain_cooler_serial)],
  ]
  const notes: Pair[] = [[s.notes, text(shipment.notes)], ...(reason ? [[s.reason, reason] satisfies Pair] : [])]

  return (
    <Stack spacing={2}>
      <Block title={s.destination} items={destination} />
      <Block title={s.times} items={times} />
      <Block title={s.load} items={load} />
      <Block title={s.notes} items={notes} />
    </Stack>
  )
}
