'use client'

import { Box, Button, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { AuditLog } from '@/lib/api/types'

import { formatChange } from './labels'

const t = es.audit

/**
 * Celda «Detalle» (spec 6C §5.2): un botón que despliega en la propia fila los cambios y la IP. Sin cambios ni IP no
 * hay nada que desplegar.
 */
export function AuditDetail({ log, expanded, onToggle }: { log: AuditLog; expanded: boolean; onToggle: () => void }) {
  if (log.changes.length === 0 && log.ip === null) return <>{es.common.empty}</>

  const panelId = `audit-detail-${log.id}`

  return (
    <Box py={1}>
      <Button
        size="small"
        aria-label={t.detailAria(log.event_label, log.subject.label)}
        aria-expanded={expanded}
        aria-controls={expanded ? panelId : undefined}
        onClick={event => {
          // El clic no llega a la fila (el DataGrid seleccionaría la celda y movería el foco).
          event.stopPropagation()
          onToggle()
        }}
      >
        {expanded ? t.hideDetail : t.showDetail}
      </Button>
      {expanded && (
        <Box id={panelId} component="ul" sx={{ m: 0, pl: 2.5 }}>
          {log.changes.length === 0 ? (
            <Typography component="li" variant="body2" color="text.secondary">
              {t.noChanges}
            </Typography>
          ) : (
            log.changes.map(change => (
              <Typography component="li" variant="body2" key={change.field}>
                {formatChange(change)}
              </Typography>
            ))
          )}
          {log.ip !== null && (
            <Typography component="li" variant="body2" color="text.secondary">
              {t.ip(log.ip)}
            </Typography>
          )}
        </Box>
      )}
    </Box>
  )
}
