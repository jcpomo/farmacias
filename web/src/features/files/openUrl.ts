/** Abre una URL (firmada, de un solo uso en el tiempo) en una pestaña nueva sin dar acceso a `window.opener`. */
export function openUrl(url: string): void {
  const link = document.createElement('a')
  link.href = url
  link.target = '_blank'
  link.rel = 'noopener noreferrer'
  document.body.appendChild(link)
  link.click()
  link.remove()
}
