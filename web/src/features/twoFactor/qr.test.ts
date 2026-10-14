import { formatSecret, qrDataUrl } from './qr'

describe('qrDataUrl', () => {
  it('genera un SVG en una URL data: sin salir del navegador', async () => {
    const url = await qrDataUrl('otpauth://totp/Gesfar:ana%40farmacia.es?secret=JBSWY3DPEHPK3PXP&issuer=Gesfar')

    expect(url.startsWith('data:image/svg+xml;charset=utf-8,')).toBe(true)
    expect(decodeURIComponent(url.split(',')[1] ?? '')).toContain('<svg')
  })
})

describe('formatSecret', () => {
  it('agrupa de cuatro en cuatro', () => {
    expect(formatSecret('JBSWY3DPEHPK3PXP')).toBe('JBSW Y3DP EHPK 3PXP')
    expect(formatSecret('ABCDEF')).toBe('ABCD EF')
    expect(formatSecret('')).toBe('')
  })
})
