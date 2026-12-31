'use client'

import { createTheme } from '@mui/material/styles'
import { esES as coreEsES } from '@mui/material/locale'
import { esES as gridEsES } from '@mui/x-data-grid/locales'

export const theme = createTheme(
  {
    // Con `cssVariables: true` a secas, MUI no tiene selector de esquema y sus estilos «oscuros» se aplican siempre
    // (el autocompletado de OutlinedInput salía azul #266798). Con la clase, solo valen bajo `.dark`, que no existe.
    cssVariables: { colorSchemeSelector: 'class' },
    palette: {
      mode: 'light',
      primary: { main: '#0F766E' },
      secondary: { main: '#1D4ED8' },
      background: { default: '#F6F8F8', paper: '#FFFFFF' },
    },
    shape: { borderRadius: 10 },
    typography: {
      fontFamily: 'var(--font-inter), system-ui, sans-serif',
      h1: { fontSize: '1.75rem', fontWeight: 600 },
      h2: { fontSize: '1.375rem', fontWeight: 600 },
      h3: { fontSize: '1.125rem', fontWeight: 600 },
    },
    components: {
      MuiButton: {
        defaultProps: { disableElevation: true },
        styleOverrides: { root: { textTransform: 'none', fontWeight: 600 } },
      },
      MuiCard: { defaultProps: { variant: 'outlined' } },
      // El autocompletado de Chrome pinta su propio fondo (azul oscuro con el sistema en modo oscuro): se tapa con una
      // sombra interior del color del campo y se mantiene el texto del tema.
      MuiInputBase: {
        styleOverrides: {
          input: {
            '&:-webkit-autofill': {
              WebkitBoxShadow: '0 0 0 100px var(--mui-palette-background-paper) inset',
              WebkitTextFillColor: 'var(--mui-palette-text-primary)',
              caretColor: 'var(--mui-palette-text-primary)',
              borderRadius: 'inherit',
            },
          },
        },
      },
      // Sin autocompletado del navegador por defecto: las direcciones y datos de centros, farmacias y usuarios no son
      // los de quien escribe, y Chrome rellenaba campos al azar (una tarjeta en «Provincia»). Los formularios de la
      // propia cuenta (login, contraseñas, alta, perfil) declaran su `autoComplete`.
      MuiTextField: { defaultProps: { size: 'small', fullWidth: true, autoComplete: 'off' } },
    },
  },
  coreEsES,
  gridEsES
)
