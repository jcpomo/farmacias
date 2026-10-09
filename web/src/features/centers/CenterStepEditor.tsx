'use client'

import {
  Button,
  Card,
  CardContent,
  CircularProgress,
  Stack,
  Step,
  StepButton,
  Stepper,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { LoadError } from '@/components/feedback/LoadError'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Center, CenterOptions } from '@/lib/api/types'

import { useCenter, useCenterOptions, useUpdateCenterStep } from './api'
import { showIssues, stepIssues, stepPayload, type StepContext } from './schemas'
import { applyCenterErrors } from './schemas/errors'
import { CENTER_STEPS, centerToForm, type CenterForm, type CenterStep } from './schemas/form'
import { CenterStepFields } from './steps/CenterStepFields'
import type { PharmacyOption } from './steps/types'
import { useStepFocus } from './useStepFocus'
import { useUnsavedChangesGuard } from './useUnsavedChangesGuard'

const t = es.centers
const CTX: StepContext = { mode: 'internal' }

export function CenterStepEditor({ id, initialStep }: { id: number; initialStep: CenterStep }) {
  const center = useCenter(id)
  const options = useCenterOptions()

  if (center.isPending || options.isPending) return <CircularProgress aria-label={es.common.loading} />
  if (center.error || !center.data) return <LoadError error={center.error} onRetry={center.refetch} />
  if (options.error || !options.data) return <LoadError error={options.error} onRetry={options.refetch} />

  return <StepEditorForm key={center.data.id} center={center.data} options={options.data} initialStep={initialStep} />
}

function StepEditorForm({
  center,
  options,
  initialStep,
}: {
  center: Center
  options: CenterOptions
  initialStep: CenterStep
}) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const [step, setStep] = useState<CenterStep>(initialStep)
  const [planLimit, setPlanLimit] = useState(false)
  // El formulario lleva la ficha completa: las reglas que cruzan pasos usan lo guardado del otro paso (anexo).
  const form = useForm<CenterForm>({ defaultValues: centerToForm(center) })
  const { getValues, reset, setError, clearErrors, formState } = form
  const save = useUpdateCenterStep(center.id)
  const { fieldsRef, headingRef, focusFirstError, focusStep } = useStepFocus()

  useUnsavedChangesGuard(formState.isDirty, t.unsavedConfirm)

  // Farmacias elegibles: las de la sesión. La API solo devuelve las farmacias del centro que ve quien consulta (y
  // conserva las demás por su cuenta); si la sesión está desfasada y llega una que no está en ella, se muestra
  // desactivada y se reenvía, como en `UserForm`.
  const own = session?.account?.pharmacies ?? []
  const ownIds = new Set(own.map(pharmacy => pharmacy.id))
  const pharmacyOptions: PharmacyOption[] = [
    ...own,
    ...center.pharmacies.filter(pharmacy => !ownIds.has(pharmacy.id)).map(pharmacy => ({ ...pharmacy, foreign: true })),
  ]

  const goTo = (next: CenterStep) => {
    if (next === step) return
    if (formState.isDirty && !window.confirm(t.unsavedStep)) return

    reset(centerToForm(center))
    setPlanLimit(false)
    setStep(next)
    focusStep()
    router.replace(`/centros/${center.id}/editar?paso=${next}`, { scroll: false })
  }

  const submit = async () => {
    clearErrors()
    const values = getValues()
    const issues = stepIssues(step, values, CTX)

    if (issues.length > 0) {
      showIssues(issues, setError)
      focusFirstError()

      return
    }

    setPlanLimit(false)

    try {
      const saved = await save.mutateAsync({ step, payload: stepPayload(step, values, 'internal') })
      reset(centerToForm(saved))
      enqueueSnackbar(t.stepSaved, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'PLAN_LIMIT_REACHED') {
        setPlanLimit(true)
        setError('status', { type: 'server', message: t.validation.statusLimit })
        focusFirstError()

        return
      }

      if (applyCenterErrors(apiError, setError, step) === null) enqueueSnackbar(apiError.message, { variant: 'error' })
      else focusFirstError()
    }
  }

  return (
    <FormProvider {...form}>
      <Stack
        component="form"
        spacing={3}
        noValidate
        onSubmit={event => {
          event.preventDefault()
          void submit()
        }}
      >
        <Stack
          direction={{ xs: 'column', sm: 'row' }}
          justifyContent="space-between"
          alignItems={{ sm: 'center' }}
          spacing={2}
        >
          <Typography variant="h1">{t.editTitle(center.nombre_centro)}</Typography>
          <Button component={Link} href={`/centros/${center.id}`}>
            {t.backToDetail}
          </Button>
        </Stack>
        {planLimit && <PlanLimitNotice resource="centers" />}
        <Typography variant="caption" color="text.secondary" sx={{ display: { xs: 'block', sm: 'none' } }}>
          {t.stepCaption(step, t.steps.length, t.steps[step - 1])}
        </Typography>
        {/* Por debajo de `sm` los siete pasos no caben con su etiqueta: solo el icono (la etiqueta pasa a aria-label). */}
        <Stepper
          nonLinear
          activeStep={step - 1}
          alternativeLabel
          sx={{ '& .MuiStepLabel-label': { display: { xs: 'none', sm: 'block' } } }}
        >
          {CENTER_STEPS.map(candidate => (
            <Step key={candidate}>
              <StepButton aria-label={t.steps[candidate - 1]} onClick={() => goTo(candidate)}>
                {t.steps[candidate - 1]}
              </StepButton>
            </Step>
          ))}
        </Stepper>
        <Card>
          <CardContent>
            <Stack spacing={3}>
              <Typography variant="h2" component="h2" tabIndex={-1} ref={headingRef} sx={{ outline: 'none' }}>
                {t.stepTitles[step - 1]}
              </Typography>
              <div ref={fieldsRef}>
                <CenterStepFields step={step} mode="internal" options={options} pharmacyOptions={pharmacyOptions} />
              </div>
            </Stack>
          </CardContent>
        </Card>
        <Stack direction="row" justifyContent="flex-end">
          <Button type="submit" variant="contained" disabled={save.isPending}>
            {t.saveStep}
          </Button>
        </Stack>
      </Stack>
    </FormProvider>
  )
}
