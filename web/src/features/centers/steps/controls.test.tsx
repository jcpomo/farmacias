import { render, screen } from '@testing-library/react'
import { useEffect } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { CenterForm } from '../schemas/form'
import { emptyCenterForm } from '../schemas/form'

import { OptionCheckboxes, YesNoRadios } from './controls'

function WithErrors() {
  const form = useForm<CenterForm>({ defaultValues: emptyCenterForm() })
  const { setError } = form

  useEffect(() => {
    setError('urgencia_medicacion', { message: 'Indica una opción' })
    setError('custodia', { message: 'Marca al menos una' })
  }, [setError])

  return (
    <FormProvider {...form}>
      <YesNoRadios name="urgencia_medicacion" label="Urgencia" />
      <OptionCheckboxes name="custodia" label="Custodia" options={[{ value: 'a', label: 'A' }]} />
    </FormProvider>
  )
}

describe('controles de grupo', () => {
  it('el error de un grupo de radios o de casillas queda en su descripción accesible', async () => {
    render(<WithErrors />)

    expect(await screen.findByRole('radiogroup', { name: /^Urgencia/ })).toHaveAccessibleDescription(
      'Indica una opción'
    )
    expect(screen.getByRole('group', { name: /^Custodia/ })).toHaveAccessibleDescription('Marca al menos una')
    expect(es.common.yes).toBeTruthy()
  })
})
