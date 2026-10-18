/**
 * Telefone guardado em E.164 (+55...) exibido no formato brasileiro:
 * +5511912345678 → (11) 91234-5678; +551132345678 → (11) 3234-5678.
 * Valores fora desse padrão são devolvidos como estão.
 */
export function formatPhone(value: string): string {
  const match = /^\+55(\d{2})(\d{8,9})$/.exec(value)
  if (!match) return value
  const [, area, number] = match
  const split = number.length - 4
  return `(${area}) ${number.slice(0, split)}-${number.slice(split)}`
}
