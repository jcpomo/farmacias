import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step2Fields } from './Step2Fields'

const f = es.centers.fields

describe('Step2Fields', () => {
  it('«Especificar» solo aparece con «Otros» marcado (regla 1)', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step2Fields mode="internal" options={makeCenterOptions()} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('textbox', { name: startsWith(f.tipologia_especificar) })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('checkbox', { name: 'Otros' }))
    expect(screen.getByRole('textbox', { name: startsWith(f.tipologia_especificar) })).toHaveAttribute(
      'placeholder',
      es.centers.help.tipologia_especificar
    )

    await userEvent.click(screen.getByRole('checkbox', { name: 'Otros' }))
    expect(screen.queryByRole('textbox', { name: startsWith(f.tipologia_especificar) })).not.toBeInTheDocument()
  })
})
