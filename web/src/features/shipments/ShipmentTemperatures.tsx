import {
  Button,
  Card,
  Chip,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  Typography,
} from '@mui/material'

import { es } from '@/i18n/es'
import type { Shipment, TemperatureRange } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { coolerLabel } from './labels'

const t = es.shipments
const tt = t.temperatures

const number = new Intl.NumberFormat('es-ES', { maximumFractionDigits: 2 })
const celsius = (value: number) => tt.value(number.format(value))
const range = (value: TemperatureRange) => tt.range(number.format(value.min), number.format(value.max))

/** Pestaña «Temperaturas»: las fuera de rango (calculado por la API al guardar) en rojo, con los rangos a la vista. */
export function ShipmentTemperatures({ shipment, onAdd }: { shipment: Shipment; onAdd: () => void }) {
  const carries = shipment.has_room_cooler || shipment.has_cold_chain_cooler
  const logs = shipment.temperature_logs

  return (
    <Stack spacing={2}>
      <Stack
        direction={{ xs: 'column', sm: 'row' }}
        justifyContent="space-between"
        alignItems={{ sm: 'center' }}
        spacing={1}
      >
        <Typography variant="body2" color="text.secondary">
          {tt.ranges(range(shipment.temperature_ranges.room), range(shipment.temperature_ranges.cold_chain))}
        </Typography>
        {shipment.abilities.add_temperature && carries && (
          <Button variant="outlined" onClick={onAdd}>
            {tt.add}
          </Button>
        )}
      </Stack>
      {!carries && <Typography color="text.secondary">{tt.noCoolers}</Typography>}
      {logs.length === 0 ? (
        <Typography color="text.secondary">{tt.empty}</Typography>
      ) : (
        <Card>
          <TableContainer>
            <Table size="small" aria-label={t.tabs.temperatures}>
              <TableHead>
                <TableRow>
                  <TableCell>{tt.columns.cooler}</TableCell>
                  <TableCell>{tt.columns.temperature}</TableCell>
                  <TableCell>{tt.columns.recordedAt}</TableCell>
                  <TableCell>{tt.columns.recordedBy}</TableCell>
                  <TableCell>{tt.columns.notes}</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {logs.map(log => (
                  <TableRow key={log.id}>
                    <TableCell>{coolerLabel(log.cooler_type)}</TableCell>
                    <TableCell sx={log.is_out_of_range ? { color: 'error.main', fontWeight: 600 } : undefined}>
                      <Stack direction="row" spacing={1} alignItems="center">
                        <span>{celsius(log.temp_celsius)}</span>
                        {log.is_out_of_range && <Chip size="small" color="error" label={tt.outOfRange} />}
                      </Stack>
                    </TableCell>
                    <TableCell>{formatDateTime(log.recorded_at)}</TableCell>
                    <TableCell>{log.recorded_by?.name ?? tt.unknownUser}</TableCell>
                    <TableCell>{log.notes ?? es.common.empty}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </TableContainer>
        </Card>
      )}
    </Stack>
  )
}
