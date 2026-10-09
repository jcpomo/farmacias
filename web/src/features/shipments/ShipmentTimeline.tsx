import { Box, Step, StepLabel, Stepper, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { timelineOf } from './timeline'

const tl = es.shipments.timeline

export function ShipmentTimeline({ shipment }: { shipment: Shipment }) {
  const steps = timelineOf(shipment)

  return (
    <Box role="group" aria-label={tl.label} sx={{ overflowX: 'auto' }}>
      <Stepper alternativeLabel nonLinear activeStep={-1} sx={{ minWidth: 480, py: 1 }}>
        {steps.map(step => (
          <Step key={step.key} completed={step.at !== null}>
            <StepLabel
              error={step.tone === 'error'}
              optional={
                <Typography variant="caption" color="text.secondary" display="block" textAlign="center">
                  {step.at ? formatDateTime(step.at) : es.common.empty}
                </Typography>
              }
            >
              {tl[step.key]}
            </StepLabel>
          </Step>
        ))}
      </Stepper>
    </Box>
  )
}
