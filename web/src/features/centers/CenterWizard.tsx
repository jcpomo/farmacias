'use client'

import {
  Alert,
  Button,
  Card,
  CardContent,
  CircularProgress,
  Stack,
  Step,
  StepLabel,
  Stepper,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useEffect, useRef, useState } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { LoadError } from '@/components/feedback/LoadError'
import { centerLimitReached } from '@/features/billing/limits'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { CenterOptions } from '@/lib/api/types'

import { useCenterOptions, useCreateCenter } from './api'
import { clearDraft, draftKey, parseDraft, readDraftRaw, saveDraft, type CenterDraft } from './draft'
import { firstInvalidStep, showIssues, stepIssues, toCenterPayload, type StepContext } from './schemas'
import { applyCenterErrors } from './schemas/errors'
import { newCenterForm, type CenterForm, type CenterStep } from './schemas/form'
import { CenterStepFields } from './steps/CenterStepFields'
import { useStepFocus } from './useStepFocus'
import { useUnsavedChangesGuard } from './useUnsavedChangesGuard'

const t = es.centers
const CTX: StepContext = { mode: 'internal' }

/** Asistente de alta (spec §4): solo se monta en el cliente (`NewCenterView`), porque lee el borrador al empezar. */
export function CenterWizard() {
  const options = useCenterOptions()

  if (options.isPending) return <CircularProgress aria-label={es.common.loading} />
  if (options.error || !options.data) return <LoadError error={options.error} onRetry={options.refetch} />

  return <WizardForm options={options.data} />
}

function initialForm(pharmacies: readonly { id: number }[], pending: boolean): CenterForm {
  const initial = newCenterForm(pharmacies)

  return pending ? { ...initial, status: 'pending' } : initial
}

function WizardForm({ options }: { options: CenterOptions }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session, update } = useSession()
  const account = session?.account
  const pharmacies = account?.pharmacies ?? []
  const key = account?.tenant ? draftKey(account.tenant.id, account.user.id) : null

  const [foundDraft, setFoundDraft] = useState<CenterDraft | null>(() => (key ? parseDraft(readDraftRaw(key)) : null))
  const [step, setStep] = useState<CenterStep>(1)
  const [planLimitError, setPlanLimitError] = useState(false)
  const [created, setCreated] = useState(false)
  // Uso del plan de la sesión (`billing.usage.centers`: activos de todo el cliente).
  const limitReached = centerLimitReached(account)
  const form = useForm<CenterForm>({
    // Sin plazas (y sin borrador), «Pendiente» es el valor inicial, no una edición: el formulario no nace «sucio».
    defaultValues: initialForm(pharmacies, limitReached && !foundDraft),
  })
  const { getValues, setValue, reset, setError, clearErrors, subscribe, formState } = form
  const create = useCreateCenter()
  const { fieldsRef, headingRef, focusFirstError, focusStep } = useStepFocus()

  // Para leer la «suciedad» dentro del efecto sin que sus cambios lo vuelvan a lanzar (pisaría la elección del usuario).
  const dirtyRef = useRef(false)
  const { isDirty } = formState
  useEffect(() => {
    dirtyRef.current = isDirty
  }, [isDirty])

  useUnsavedChangesGuard(formState.isDirty && !created, t.unsavedConfirm)

  // Sin plazas de centros activos, el alta empieza como «Pendiente», que no ocupa plaza (spec §4).
  useEffect(() => {
    if (created || !limitReached || getValues('status') !== 'active') return

    // Si el usuario aún no ha editado nada, «Pendiente» pasa a ser el valor por defecto (el aviso de salida solo refleja ediciones).
    if (dirtyRef.current) setValue('status', 'pending')
    else reset({ ...getValues(), status: 'pending' })
    // El error de «sin plazas» (422 anterior) ya no aplica: el centro pasa a «Pendiente», que no ocupa plaza.
    clearErrors('status')
  }, [created, limitReached, getValues, setValue, reset, clearErrors])

  // El borrador se guarda en cada cambio, pero no antes de decidir qué hacer con uno anterior (no se pisa).
  useEffect(() => {
    if (!key || foundDraft || created) return

    return subscribe({
      formState: { values: true, isDirty: true },
      callback: ({ values, isDirty }) => {
        if (isDirty) saveDraft(key, { step, values })
      },
    })
  }, [key, foundDraft, created, step, subscribe])

  const goTo = (next: CenterStep) => {
    setStep(next)
    focusStep()
    if (key && !foundDraft && formState.isDirty) saveDraft(key, { step: next, values: getValues() })
  }

  const validate = (target: CenterStep): boolean => {
    clearErrors()
    const issues = stepIssues(target, getValues(), CTX)
    showIssues(issues, setError)
    if (issues.length > 0) focusFirstError()

    return issues.length === 0
  }

  const restore = () => {
    if (!foundDraft) return

    // Sin plazas, un borrador con el centro «Activo» también pasa a «Pendiente».
    const values =
      limitReached && foundDraft.values.status === 'active'
        ? { ...foundDraft.values, status: 'pending' as const }
        : foundDraft.values

    // `keepDefaultValues`: el formulario sigue «sucio» (el aviso de salida y el guardado del paso siguen activos).
    reset(values, { keepDefaultValues: true })
    setStep(foundDraft.step)
    setFoundDraft(null)
  }

  const discard = () => {
    if (key) clearDraft(key)
    setFoundDraft(null)
  }

  const next = () => {
    if (validate(step)) goTo((step + 1) as CenterStep)
  }

  const submit = async () => {
    const values = getValues()
    const invalid = firstInvalidStep(values, CTX)

    if (invalid !== null) {
      goTo(invalid)
      validate(invalid)

      return
    }

    setPlanLimitError(false)

    try {
      const center = await create.mutateAsync(toCenterPayload(values, 'internal'))
      setCreated(true)
      if (key) clearDraft(key)
      enqueueSnackbar(t.created, { variant: 'success' })
      router.push(`/centros/${center.id}`)
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'PLAN_LIMIT_REACHED') {
        setPlanLimitError(true)
        void update()
        goTo(1)
        setError('status', { type: 'server', message: t.validation.statusLimit })
        focusFirstError()

        return
      }

      // Un único POST con los 7 pasos: se vuelve al primer paso con errores y se pintan en su campo.
      const first = applyCenterErrors(apiError, setError)
      if (first !== null) {
        goTo(first)
        focusFirstError()
      } else enqueueSnackbar(apiError.message, { variant: 'error' })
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
          if (step === 7) void submit()
          else next()
        }}
      >
        {foundDraft && (
          <Alert
            severity="info"
            action={
              <Stack direction="row" spacing={1}>
                <Button color="inherit" size="small" onClick={restore}>
                  {t.draftRestore}
                </Button>
                <Button color="inherit" size="small" onClick={discard}>
                  {t.draftDiscard}
                </Button>
              </Stack>
            }
          >
            {t.draftFound}
          </Alert>
        )}
        {(limitReached || planLimitError) && (
          <Stack spacing={1}>
            <PlanLimitNotice resource="centers" />
            {limitReached && (
              <Typography variant="body2" color="text.secondary">
                {t.limitStartsPending}
              </Typography>
            )}
          </Stack>
        )}
        <Typography variant="caption" color="text.secondary" sx={{ display: { xs: 'block', md: 'none' } }}>
          {t.stepCaption(step, t.steps.length, t.steps[step - 1])}
        </Typography>
        <Stepper activeStep={step - 1} alternativeLabel sx={{ display: { xs: 'none', md: 'flex' } }}>
          {t.steps.map(label => (
            <Step key={label}>
              <StepLabel>{label}</StepLabel>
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
                <CenterStepFields step={step} mode="internal" options={options} pharmacyOptions={pharmacies} />
              </div>
            </Stack>
          </CardContent>
        </Card>
        <Stack direction="row" justifyContent="space-between" spacing={2}>
          <Button component={Link} href="/centros">
            {es.common.cancel}
          </Button>
          <Stack direction="row" spacing={1}>
            {step > 1 && <Button onClick={() => goTo((step - 1) as CenterStep)}>{t.back}</Button>}
            <Button type="submit" variant="contained" disabled={create.isPending}>
              {step === 7 ? t.create : t.next}
            </Button>
          </Stack>
        </Stack>
      </Stack>
    </FormProvider>
  )
}
