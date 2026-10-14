/**
 * URL de la API. En el build de producción es obligatoria (`next.config.ts` falla sin ella); el valor por defecto solo
 * sirve en local y en las pruebas.
 */
export const API_URL = process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8001/api'
