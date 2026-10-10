'use client'

import { Box, Card, CardContent, CircularProgress, Grid, Typography } from '@mui/material'

import { DetailItem } from '@/components/data/DetailItem'
import { useSignedFileUrl } from '@/features/files/api'
import { es } from '@/i18n/es'
import type { ShipmentSignature } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

const t = es.shipments
const dl = t.delivery

/** Pestaña «Entrega»: solo existe si hay firma. La imagen se pide con URL firmada. */
export function ShipmentDelivery({ signature }: { signature: ShipmentSignature }) {
  const url = useSignedFileUrl(signature.file_id)

  return (
    <Card>
      <CardContent>
        <Grid container spacing={3}>
          <Grid size={{ xs: 12, md: 6 }}>
            <Typography variant="body2" color="text.secondary" mb={1}>
              {dl.signature}
            </Typography>
            {url.data ? (
              <Box
                component="img"
                src={url.data}
                alt={dl.signatureAlt(signature.signer_name)}
                sx={{
                  maxWidth: '100%',
                  maxHeight: 200,
                  display: 'block',
                  bgcolor: 'common.white',
                  border: 1,
                  borderColor: 'divider',
                  borderRadius: 1,
                }}
              />
            ) : url.isError ? (
              <Typography color="error">{t.photos.loadError}</Typography>
            ) : (
              <CircularProgress size={24} aria-label={es.common.loading} />
            )}
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
              <DetailItem label={dl.signerName} value={signature.signer_name} />
              <DetailItem label={dl.signerId} value={signature.signer_id_document ?? es.common.empty} />
              <DetailItem label={dl.signedAt} value={formatDateTime(signature.signed_at)} />
            </Grid>
          </Grid>
        </Grid>
      </CardContent>
    </Card>
  )
}
