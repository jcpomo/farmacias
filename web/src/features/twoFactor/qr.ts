import QRCode from 'qrcode'

/**
 * QR de la URI `otpauth://` generado en el navegador (spec §4.6): el secreto no sale hacia ningún servicio externo.
 * SVG como `data:` (lo admite `img-src` de la CSP), sin `canvas`.
 */
export async function qrDataUrl(text: string): Promise<string> {
  const svg = await QRCode.toString(text, { type: 'svg', errorCorrectionLevel: 'M', margin: 1 })

  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`
}

/** `JBSWY3DPEHPK3PXP` → `JBSW Y3DP EHPK 3PXP`: más fácil de copiar a mano. */
export function formatSecret(secret: string): string {
  return secret.match(/.{1,4}/g)?.join(' ') ?? secret
}
