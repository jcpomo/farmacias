import { TextField } from '@mui/material'
import { ThemeProvider } from '@mui/material/styles'
import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'

import { theme } from './theme'

describe('theme', () => {
  it('desactiva el autocompletado del navegador en los campos salvo que el formulario lo declare', () => {
    render(
      <ThemeProvider theme={theme}>
        <TextField label="Provincia" />
        <TextField label="Email" autoComplete="email" />
      </ThemeProvider>
    )

    expect(screen.getByLabelText('Provincia')).toHaveAttribute('autocomplete', 'off')
    expect(screen.getByLabelText('Email')).toHaveAttribute('autocomplete', 'email')
  })

  it('no aplica los estilos oscuros de MUI (autocompletado azul) fuera de un esquema oscuro', () => {
    render(
      <ThemeProvider theme={theme}>
        <TextField label="Contraseña" />
      </ThemeProvider>
    )

    const css = Array.from(document.querySelectorAll('style'))
      .map(style => style.textContent ?? '')
      .join('')
    expect(css).toContain('#266798')
    for (const rule of css.match(/[^{}]*\{[^{}]*#266798[^{}]*\}/g) ?? []) {
      expect(rule.trim()).toMatch(/^\.dark /)
    }
  })
})
