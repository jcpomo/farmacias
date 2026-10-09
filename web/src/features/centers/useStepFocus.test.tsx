import { render, screen, waitFor } from '@testing-library/react'
import { useEffect } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { emptyCenterForm, type CenterForm } from './schemas/form'
import { CenterTextField, OptionCheckboxes, YesNoRadios } from './steps/controls'
import { findFirstInvalidControl, useStepFocus } from './useStepFocus'

const OPTIONS = [
  { value: 'a', label: 'Opción A' },
  { value: 'b', label: 'Opción B' },
]

function Harness({ errors }: { errors: (keyof CenterForm)[] }) {
  const form = useForm<CenterForm>({ defaultValues: emptyCenterForm() })
  const { fieldsRef, headingRef, focusFirstError } = useStepFocus()
  const { setError } = form

  useEffect(() => {
    for (const name of errors) setError(name, { type: 'validate', message: `Error ${name}` })
  }, [errors, setError])

  return (
    <FormProvider {...form}>
      <form>
        <h2 ref={headingRef} tabIndex={-1}>
          Título
        </h2>
        <div ref={fieldsRef}>
          <CenterTextField name="nombre_centro" label="Texto" />
          <YesNoRadios name="urgencia_medicacion" label="Radios" />
          <OptionCheckboxes name="control_medicacion" label="Casillas" options={OPTIONS} />
        </div>
        <button type="button" onClick={focusFirstError}>
          validar
        </button>
      </form>
    </FormProvider>
  )
}

const NONE: (keyof CenterForm)[] = []
const RADIOS: (keyof CenterForm)[] = ['urgencia_medicacion']
const CHECKS: (keyof CenterForm)[] = ['control_medicacion']
const TEXT: (keyof CenterForm)[] = ['nombre_centro']

describe('findFirstInvalidControl', () => {
  it('devuelve el control con aria-invalid y null si no hay errores', () => {
    const container = document.createElement('div')
    container.innerHTML = '<input aria-label="x" aria-invalid="true" />'
    expect(findFirstInvalidControl(container)?.getAttribute('aria-label')).toBe('x')

    container.innerHTML = '<input aria-label="y" />'
    expect(findFirstInvalidControl(container)).toBeNull()
  })

  it('dentro de un contenedor sin focusable devuelve el primer focusable del inválido', () => {
    const container = document.createElement('div')
    container.innerHTML = '<fieldset aria-invalid="true"><input aria-label="a" /><input aria-label="b" /></fieldset>'

    expect(findFirstInvalidControl(container)?.getAttribute('aria-label')).toBe('a')
  })
})

describe('useStepFocus', () => {
  it.each([
    ['un campo de texto', TEXT, /^Texto/, 'textbox'],
    ['un grupo de radios', RADIOS, /^Sí/, 'radio'],
    ['un grupo de casillas', CHECKS, /^Opción A/, 'checkbox'],
  ] as const)('enfoca el primer control inválido: %s', async (_name, errors, label, role) => {
    render(<Harness errors={errors} />)

    screen.getByRole('button', { name: 'validar' }).click()

    await waitFor(() => expect(screen.getByRole(role, { name: label })).toHaveFocus())
  })

  it('sin errores no mueve el foco', () => {
    render(<Harness errors={NONE} />)

    screen.getByRole('button', { name: 'validar' }).click()

    expect(document.body).toHaveFocus()
  })
})
