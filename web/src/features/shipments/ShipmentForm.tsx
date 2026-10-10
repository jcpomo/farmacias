'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Stack } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { useUnsavedChangesGuard } from '@/features/centers/useUnsavedChangesGuard'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { NamedRef, Shipment } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useCreateShipment, useUpdateShipment } from './api'
import { applyShipmentErrors } from './schemas/errors'
import { shipmentFormSchema, toShipmentPayload, type ShipmentFormValues } from './schemas/form'
import { ShipmentFormFields } from './ShipmentFormFields'

const t = es.shipments

type Props = {
  defaultValues: ShipmentFormValues
  /** Farmacias visibles de la sesión. */
  pharmacies: NamedRef[]
  /** El albarán que se edita (borrador o pendiente). Sin él, es un alta. */
  shipment?: Shipment
}

/** Alta y edición en una página por secciones (spec §4). */
export function ShipmentForm({ defaultValues, pharmacies, shipment }: Props) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { can } = usePermissions()
  const create = useCreateShipment()
  const update = useUpdateShipment(shipment?.id ?? 0)
  const form = useForm<ShipmentFormValues>({
    resolver: zodResolver(shipmentFormSchema),
    defaultValues,
    shouldFocusError: false,
  })
  const { handleSubmit, setError, formState } = form
  const [saved, setSaved] = useState(false)
  // `shouldFocusError` de RHF enfoca el ref del campo, que en los desplegables es el input oculto: el foco lo pone
  // `useStepFocus` en el primer control con `aria-invalid`.
  const { fieldsRef, focusFirstError } = useStepFocus()
  const pending = shipment?.status === 'pending'
  const canPublish = !pending && can('shipments.publish')

  useUnsavedChangesGuard(formState.isDirty && !saved, t.unsavedConfirm)

  const submit = (publish: boolean) =>
    handleSubmit(async values => {
      // Publicar exige conductor y un pendiente no puede quedarse sin él (spec §2): se avisa sin llamar a la API.
      if ((publish || pending) && values.driver_id === '') {
        setError('driver_id', {
          type: 'required',
          message: pending ? t.driverRequiredPending : t.driverRequiredToPublish,
        })
        focusFirstError()
        return
      }

      const { payload, itemRows } = toShipmentPayload(values, { publish, original: shipment ?? null })

      try {
        const result = shipment ? await update.mutateAsync(payload) : await create.mutateAsync(payload)
        setSaved(true)
        enqueueSnackbar(publish ? t.savedPublished : pending ? t.savedChanges : t.savedDraft, { variant: 'success' })
        router.push(`/albaranes/${result.id}`)
      } catch (error) {
        const apiError = toApiError(error)

        // Las mismas `itemRows` de este envío: las filas vacías no viajaron y `items.N` cuenta solo las enviadas.
        const allPainted = applyShipmentErrors(apiError, setError, itemRows)

        // También con un mapeo parcial: lo pintado se enfoca y el resto se avisa. Sin campos inválidos no hace nada.
        focusFirstError()
        if (!allPainted) enqueueSnackbar(apiError.message, { variant: 'error' })
      }
    }, focusFirstError)

  // Tras guardar, hasta que termina la navegación, no se puede volver a enviar (duplicaría el alta).
  const busy = formState.isSubmitting || saved

  return (
    <FormProvider {...form}>
      <Stack component="form" spacing={3} onSubmit={submit(false)} noValidate>
        <Stack ref={fieldsRef} spacing={3}>
          <ShipmentFormFields
            pharmacies={pharmacies}
            saved={
              shipment ? { pharmacy: shipment.pharmacy, center: shipment.center, driver: shipment.driver } : undefined
            }
          />
        </Stack>
        <Stack direction={{ xs: 'column-reverse', sm: 'row' }} justifyContent="flex-end" spacing={2}>
          <Button component={Link} href={shipment ? `/albaranes/${shipment.id}` : '/albaranes'}>
            {es.common.cancel}
          </Button>
          {pending ? (
            <Button type="submit" variant="contained" disabled={busy}>
              {t.saveChanges}
            </Button>
          ) : (
            <>
              <Button type="submit" variant={canPublish ? 'outlined' : 'contained'} disabled={busy}>
                {t.saveDraft}
              </Button>
              {canPublish && (
                <Button variant="contained" onClick={event => void submit(true)(event)} disabled={busy}>
                  {t.saveAndPublish}
                </Button>
              )}
            </>
          )}
        </Stack>
      </Stack>
    </FormProvider>
  )
}
