/**
 * Nombre de archivo de `Content-Disposition` (`filename*=UTF-8''…` o `filename=…`). Si la cabecera no llega
 * (CORS no la expone) o no trae nombre, `fallback`.
 */
export function filenameFrom(header: unknown, fallback: string): string {
  if (typeof header !== 'string') return fallback

  const encoded = /filename\*\s*=\s*UTF-8''([^;]+)/i.exec(header)?.[1]

  if (encoded) {
    try {
      return decodeURIComponent(encoded.trim())
    } catch {
      // Codificación rota: se prueba con `filename=`.
    }
  }

  const plain = /filename\s*=\s*"?([^";]+)"?/i.exec(header)?.[1]?.trim()

  return plain || fallback
}

/** Guarda un blob ya descargado (p. ej. un PDF pedido con el token de la sesión) con su nombre. */
export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  // Se libera después de que el navegador haya empezado la descarga.
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
