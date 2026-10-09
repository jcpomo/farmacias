/**
 * Nombre accesible que empieza por `text`. Los campos obligatorios de MUI añaden « *» a la etiqueta y los `select`
 * incluyen el valor mostrado: con esto se buscan igual. Escapa los caracteres especiales de las etiquetas («¿», «(»…).
 */
export function startsWith(text: string): RegExp {
  return new RegExp(`^${text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`)
}
