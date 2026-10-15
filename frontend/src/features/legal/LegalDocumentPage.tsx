import { useCallback } from 'react'
import { Link, useParams } from 'react-router'
import { Brand } from '../../components/brand/Brand'
import { Alert } from '../../components/ui/Alert'
import { LoadingState } from '../../components/ui/StatusViews'
import { apiRequest } from '../../lib/api/http'
import { useApiResource } from '../../lib/hooks/useApiResource'
import styles from './LegalDocumentPage.module.css'

interface PublishedDocument {
  type: string
  type_label: string
  title: string
  version: number
  effective_from: string | null
  body_hash: string
  body: string
}

/** Versão publicada de um documento legal do N1Rota (leitura pública). */
export function LegalDocumentPage() {
  const { type = '' } = useParams()
  const loader = useCallback(
    async (signal: AbortSignal) =>
      (
        await apiRequest<{ data: PublishedDocument }>(
          `/legal/documents/${encodeURIComponent(type)}`,
          { signal },
        )
      ).data,
    [type],
  )
  const resource = useApiResource(loader)
  const document = resource.data

  return (
    <div className={styles.page}>
      <header className={styles.header}>
        <Link to="/" aria-label="N1Rota — início">
          <Brand />
        </Link>
      </header>
      <main id="conteudo" className={styles.main}>
        {resource.isLoading && <LoadingState />}
        {resource.error && (
          <Alert tone="info" title="Documento indisponível">
            Não há versão publicada deste documento no N1Rota. Consulte as páginas legais em
            nissitec.com.br.
          </Alert>
        )}
        {document && (
          <article>
            <h1 className={styles.title}>{document.title}</h1>
            <p className={styles.meta}>
              {document.type_label} · versão {document.version}
              {document.effective_from &&
                ` · vigente desde ${new Intl.DateTimeFormat('pt-BR').format(new Date(`${document.effective_from}T12:00:00`))}`}
            </p>
            <div className={styles.body}>{document.body}</div>
            <p className={styles.hash}>Código de verificação (SHA-256): {document.body_hash}</p>
          </article>
        )}
      </main>
    </div>
  )
}
