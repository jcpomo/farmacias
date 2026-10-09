'use client'

import { screen } from '@testing-library/react'
import type { ReactNode } from 'react'
import { FormProvider, useForm, useWatch } from 'react-hook-form'

import type { CenterForm } from '@/features/centers/schemas/form'

function FormValues() {
  const values = useWatch<CenterForm>()

  return <output data-testid="form-values">{JSON.stringify(values)}</output>
}

/** Monta pasos del asistente con un formulario real y deja leer sus valores con `formValues()`. */
export function CenterFormHarness({ values, children }: { values: CenterForm; children: ReactNode }) {
  const form = useForm<CenterForm>({ defaultValues: values })

  return (
    <FormProvider {...form}>
      {children}
      <FormValues />
    </FormProvider>
  )
}

export function formValues(): CenterForm {
  return JSON.parse(screen.getByTestId('form-values').textContent ?? '{}') as CenterForm
}
