import type { DriverProfile } from '../../lib/api/contracts'

/**
 * Preferência de interface: último perfil (owner/renter) selecionado.
 * Guarda apenas o identificador do perfil — nunca credenciais ou dados
 * financeiros — e é sempre revalidada contra os perfis vindos do servidor.
 */
const STORAGE_KEY = 'n1rota.activeProfileId'

export function rememberActiveProfile(profileId: string): void {
  try {
    localStorage.setItem(STORAGE_KEY, profileId)
  } catch {
    // Armazenamento indisponível (modo privado): a preferência não persiste.
  }
}

export function forgetActiveProfile(): void {
  try {
    localStorage.removeItem(STORAGE_KEY)
  } catch {
    // Sem armazenamento disponível: nada a remover.
  }
}

export function pickActiveProfile(profiles: DriverProfile[]): DriverProfile | null {
  let preferredId: string | null = null

  try {
    preferredId = localStorage.getItem(STORAGE_KEY)
  } catch {
    preferredId = null
  }

  const active = profiles.filter((profile) => profile.status === 'active')

  return active.find((profile) => profile.id === preferredId) ?? active[0] ?? null
}
