import '@testing-library/jest-dom/vitest'

// Las pruebas de fechas (cambio de hora) dependen de la zona horaria: se fija la de los usuarios.
process.env.TZ = 'Europe/Madrid'
