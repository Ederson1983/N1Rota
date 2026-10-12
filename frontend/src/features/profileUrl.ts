/** Caminho de um recurso aninhado ao perfil operacional. */
export function profileUrl(profileId: string, resource: string): string {
  return `/profiles/${encodeURIComponent(profileId)}/${resource}`
}
