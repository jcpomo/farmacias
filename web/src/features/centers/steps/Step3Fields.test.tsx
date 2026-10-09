import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm, type CenterForm } from '../schemas/form'

import { Step3Fields } from './Step3Fields'

const f = es.centers.fields
const options = makeCenterOptions()
const plantas = () => screen.getByRole('textbox', { name: startsWith(f.numero_plantas) })

function renderStep(values: CenterForm) {
  render(
    <CenterFormHarness values={values}>
      <Step3Fields mode="internal" options={options} />
    </CenterFormHarness>
  )
}

function ServerError({ name, message }: { name: 'numero_plantas'; message: string }) {
  const { setError } = useFormContext<CenterForm>()

  useEffect(() => {
    setError(name, { type: 'server', message })
  }, [name, message, setError])

  return null
}

describe('Step3Fields', () => {
  it('pide las camas de cada planta según el número de plantas', async () => {
    renderStep(emptyCenterForm())

    await userEvent.type(plantas(), '2')

    expect(screen.getByRole('textbox', { name: startsWith(f.camas('Planta Baja')) })).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: startsWith(f.camas('Planta 2')) })).toBeInTheDocument()
  })

  it('«Solo planta baja» oculta el número de plantas y deja solo la baja', async () => {
    renderStep({ ...emptyCenterForm(), numero_plantas: '1', camas_por_planta: { planta_baja: '4', planta_1: '9' } })

    await userEvent.click(screen.getByRole('switch', { name: f.solo_planta_baja }))

    expect(screen.queryByRole('textbox', { name: startsWith(f.numero_plantas) })).not.toBeInTheDocument()
    expect(formValues().camas_por_planta).toEqual({ planta_baja: '4', planta_1: '9' })
    expect(screen.getAllByRole('textbox')).toHaveLength(2) // camas de la baja y comedores
  })

  it('al reducir plantas oculta las que ya no existen pero conserva sus datos; al volver a subir los recupera', async () => {
    renderStep({
      ...emptyCenterForm(),
      numero_plantas: '3',
      camas_por_planta: { planta_baja: '5', planta_1: '6', planta_2: '7', planta_3: '8' },
      numero_comedores: '2',
      ubicacion_comedores: ['planta_1', 'planta_3'],
      ubicacion_farmacia: ['planta_3'],
    })

    await userEvent.clear(plantas())
    await userEvent.type(plantas(), '1')

    expect(formValues()).toMatchObject({
      camas_por_planta: { planta_baja: '5', planta_1: '6', planta_2: '7', planta_3: '8' },
      ubicacion_comedores: ['planta_1', 'planta_3'],
      ubicacion_farmacia: ['planta_3'],
    })
    expect(screen.getAllByRole('checkbox').map(box => box.closest('label')?.textContent)).toEqual([
      'Planta Baja',
      'Planta 1',
    ])

    await userEvent.clear(plantas())
    await userEvent.type(plantas(), '3')

    expect(screen.getByRole('textbox', { name: startsWith(f.camas('Planta 2')) })).toHaveValue('7')
    expect(screen.getByRole('textbox', { name: startsWith(f.camas('Planta 3')) })).toHaveValue('8')
  })

  it('sin comedores no pide su ubicación (regla 3)', async () => {
    renderStep({ ...emptyCenterForm(), numero_comedores: '1' })

    expect(screen.getByRole('group', { name: startsWith(f.ubicacion_comedores) })).toBeInTheDocument()

    await userEvent.clear(screen.getByRole('textbox', { name: startsWith(f.numero_comedores) }))
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.numero_comedores) }), '0')

    expect(screen.queryByRole('group', { name: startsWith(f.ubicacion_comedores) })).not.toBeInTheDocument()
  })

  it('con «Solo planta baja» muestra bajo el interruptor el error del servidor de numero_plantas', () => {
    const message = 'Quita antes esa planta de la ubicación de la farmacia.'
    render(
      <CenterFormHarness values={{ ...emptyCenterForm(), solo_planta_baja: true }}>
        <Step3Fields mode="internal" options={options} />
        <ServerError name="numero_plantas" message={message} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('textbox', { name: startsWith(f.numero_plantas) })).not.toBeInTheDocument()
    expect(screen.getByText(message)).toBeInTheDocument()
  })
})
