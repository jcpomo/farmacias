import { Card, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { ShipmentStatusChange } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { statusLabel } from './labels'

const t = es.shipments
const h = t.history

/** Pestaña «Historial»: cada cambio de estado con usuario, motivo y fecha (la API lo envía en orden). */
export function ShipmentHistory({ history }: { history: ShipmentStatusChange[] }) {
  if (history.length === 0) return <Typography color="text.secondary">{h.empty}</Typography>

  return (
    <Card>
      <TableContainer>
        <Table size="small" aria-label={t.tabs.history}>
          <TableHead>
            <TableRow>
              <TableCell>{h.columns.date}</TableCell>
              <TableCell>{h.columns.change}</TableCell>
              <TableCell>{h.columns.by}</TableCell>
              <TableCell>{h.columns.reason}</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {history.map(change => (
              <TableRow key={change.id}>
                <TableCell>{formatDateTime(change.changed_at)}</TableCell>
                <TableCell>
                  {change.from_status === null
                    ? h.created(statusLabel(change.to_status))
                    : h.change(statusLabel(change.from_status), statusLabel(change.to_status))}
                </TableCell>
                <TableCell>{change.changed_by?.name ?? h.unknownUser}</TableCell>
                <TableCell>{change.reason ?? es.common.empty}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </TableContainer>
    </Card>
  )
}
