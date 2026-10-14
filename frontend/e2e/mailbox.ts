import { expect } from '@playwright/test'

/** API do Mailpit do projeto (infra/docker-compose.yml). Nada sai da máquina. */
const MAILPIT_API = 'http://127.0.0.1:54326/api/v1'

interface MailpitSummary {
  ID: string
  Subject: string
}

/**
 * Espera o e-mail com o assunto informado chegar ao destinatário e devolve o
 * link de ação do SPA (confirmação ou redefinição) do corpo. O envio acontece depois da resposta da API.
 */
export async function linkFromLatestEmail(to: string, subject: string): Promise<string> {
  let messageId: string | undefined

  await expect
    .poll(
      async () => {
        const query = encodeURIComponent(`to:"${to}" subject:"${subject}"`)
        const response = await fetch(`${MAILPIT_API}/search?query=${query}`)
        const body = (await response.json()) as { messages: MailpitSummary[] }
        messageId = body.messages[0]?.ID
        return messageId
      },
      { message: `e-mail "${subject}" para ${to}`, timeout: 20_000 },
    )
    .toBeTruthy()

  const message = (await (await fetch(`${MAILPIT_API}/message/${messageId}`)).json()) as {
    Text: string
  }
  // O cabeçalho do e-mail também tem um link (o nome do app); interessa o de ação.
  const link =
    /https?:\/\/[^\s\])]+\/(?:verificar-email|redefinir-senha|confirmar-exclusao|ativar)\?[^\s\])]+/.exec(
      message.Text,
    )?.[0]
  expect(link, 'link no corpo do e-mail').toBeTruthy()
  return link as string
}
