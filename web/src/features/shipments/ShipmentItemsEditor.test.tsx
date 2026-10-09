import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { FormProvider, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'

import type * as FormModule from './schemas/form'
import { emptyItem, emptyShipmentForm, type ShipmentFormValues } from './schemas/form'
import { ShipmentItemsEditor } from './ShipmentItemsEditor'

vi.mock('./schemas/form', async importOriginal => ({
  ...(await importOriginal<typeof FormModule>()),
  MAX_ITEMS: 2,
}))

const t = es.shipments

function Harness() {
  const form = useForm<ShipmentFormValues>({ defaultValues: { ...emptyShipmentForm(10), items: [emptyItem()] } })

  return (
    <FormProvider {...form}>
      <ShipmentItemsEditor />
      <button type="button" onClick={() => form.setError('items.0.name', { message: 'Falta el nombre.' })}>
        fallar
      </button>
    </FormProvider>
  )
}

describe('ShipmentItemsEditor', () => {
  it('al llegar al máximo de líneas no deja añadir más y lo explica', async () => {
    render(<Harness />)

    await userEvent.click(screen.getByRole('button', { name: t.addItem }))

    expect(screen.getAllByRole('group')).toHaveLength(2)
    expect(screen.getByRole('button', { name: t.addItem })).toBeDisabled()
    expect(screen.getByText(t.validation.maxItems)).toBeInTheDocument()
  })

  it('cada fila tiene controles con nombre propio y el error de una línea sale en ella', async () => {
    render(<Harness />)

    await userEvent.click(screen.getByRole('button', { name: t.addItem }))
    const first = screen.getByRole('textbox', { name: `${t.item.name} (${t.itemTitle(1)})` })
    const second = screen.getByRole('textbox', { name: `${t.item.name} (${t.itemTitle(2)})` })
    expect(first).not.toBe(second)

    await userEvent.click(screen.getByRole('button', { name: 'fallar' }))

    expect(first).toHaveAttribute('aria-invalid', 'true')
    expect(second).not.toHaveAttribute('aria-invalid', 'true')
    expect(
      within(screen.getByRole('group', { name: t.itemTitle(1) })).getByText('Falta el nombre.')
    ).toBeInTheDocument()
  })
})
