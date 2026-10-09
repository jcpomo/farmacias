import { render, screen, waitFor } from '@testing-library/react'

import { findFirstInvalidControl, useStepFocus } from './useStepFocus'

function Harness({ markup }: { markup: string }) {
  const { fieldsRef, headingRef, focusFirstError } = useStepFocus()

  return (
    <form>
      <h2 ref={headingRef} tabIndex={-1}>
        Título
      </h2>
      <div ref={fieldsRef} dangerouslySetInnerHTML={{ __html: markup }} />
      <button type="button" onClick={focusFirstError}>
        validar
      </button>
    </form>
  )
}

const GROUP = `
  <div class="MuiFormControl-root"><input aria-label="ok" /></div>
  <fieldset class="MuiFormControl-root Mui-error"><input type="radio" aria-label="a" /><input type="radio" aria-label="b" /></fieldset>
  <div class="MuiFormControl-root Mui-error"><input aria-label="texto" aria-invalid="true" /></div>`

describe('findFirstInvalidControl', () => {
  it('en un grupo de radios o casillas con error devuelve su primer input', () => {
    const container = document.createElement('div')
    container.innerHTML = GROUP

    expect(findFirstInvalidControl(container)?.getAttribute('aria-label')).toBe('a')
  })

  it('devuelve el control con aria-invalid y null si no hay errores', () => {
    const container = document.createElement('div')
    container.innerHTML = '<input aria-label="x" aria-invalid="true" />'
    expect(findFirstInvalidControl(container)?.getAttribute('aria-label')).toBe('x')

    container.innerHTML = '<input aria-label="y" />'
    expect(findFirstInvalidControl(container)).toBeNull()
  })
})

describe('useStepFocus', () => {
  it('enfoca el primer control inválido, también si es un grupo', async () => {
    render(<Harness markup={GROUP} />)

    screen.getByRole('button', { name: 'validar' }).click()

    await waitFor(() => expect(screen.getByRole('radio', { name: 'a' })).toHaveFocus())
  })
})
