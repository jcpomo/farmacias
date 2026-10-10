import { Card, Chip, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { ShipmentItem } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

const t = es.shipments
const ti = t.item

/** Pestaña «Líneas»: las devueltas llevan su motivo. */
export function ShipmentItemsTable({ items }: { items: ShipmentItem[] }) {
  if (items.length === 0) return <Typography color="text.secondary">{t.noItems}</Typography>

  return (
    <Card>
      <TableContainer>
        <Table size="small" aria-label={t.tabs.items}>
          <TableHead>
            <TableRow>
              <TableCell>{t.itemsTable.position}</TableCell>
              <TableCell>{ti.name}</TableCell>
              <TableCell>{ti.national_code}</TableCell>
              <TableCell align="right">{ti.quantity}</TableCell>
              <TableCell>{ti.batch}</TableCell>
              <TableCell>{ti.expiry_date}</TableCell>
              <TableCell>{ti.requires_cold_chain}</TableCell>
              <TableCell>{t.itemsTable.status}</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {items.map((item, index) => (
              <TableRow key={item.id}>
                <TableCell>{index + 1}</TableCell>
                <TableCell>
                  {item.name}
                  {item.notes && (
                    <Typography variant="caption" color="text.secondary" display="block">
                      {item.notes}
                    </Typography>
                  )}
                </TableCell>
                <TableCell>{item.national_code ?? es.common.empty}</TableCell>
                <TableCell align="right">{item.quantity}</TableCell>
                <TableCell>{item.batch ?? es.common.empty}</TableCell>
                <TableCell>{formatDate(item.expiry_date)}</TableCell>
                <TableCell>{item.requires_cold_chain ? es.common.yes : es.common.no}</TableCell>
                <TableCell>
                  {item.is_returned ? (
                    <Chip
                      size="small"
                      color="warning"
                      label={
                        item.return_reason ? t.itemsTable.returnedWithReason(item.return_reason) : t.itemsTable.returned
                      }
                    />
                  ) : (
                    es.common.empty
                  )}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </TableContainer>
    </Card>
  )
}
