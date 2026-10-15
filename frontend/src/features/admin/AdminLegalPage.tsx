import { useCallback, useState, type FormEvent } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { Checkbox } from '../../components/ui/Checkbox'
import { SelectField, TextField } from '../../components/ui/Field'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import {
  approveLegalDocument,
  fetchLegalDocument,
  fetchLegalDocuments,
  publishLegalDocument,
  saveLegalDraft,
  type LegalDocumentSummary,
  type LegalType,
} from './commercialApi'
import { useAdminResource } from './adminHooks'
import { useAdminSession } from './AdminSessionContext'
import { LEGAL_STATUS_LABELS, formatDate, formatDateTime } from './labels'
import styles from './AdminPages.module.css'

const TYPE_OPTIONS: { value: LegalType; label: string }[] = [
  { value: 'terms_of_use', label: 'Termos de Uso' },
  { value: 'privacy_policy', label: 'Política de Privacidade' },
  { value: 'subscription_contract', label: 'Contrato de Assinatura' },
]

/** Versões dos documentos legais: rascunho → aprovado → publicado (sem retroatividade). */
export function AdminLegalPage() {
  const { admin } = useAdminSession()
  const loader = useCallback((signal: AbortSignal) => fetchLegalDocuments(signal), [])
  const resource = useAdminResource(loader)
  const canManage = admin?.permissions.includes('manage_legal_documents') ?? false

  return (
    <>
      <PageHeader
        title="Contratos e termos"
        subtitle="Versões, aprovação, publicação e aceites registrados"
      />
      <div className={styles.stack}>
        <Alert tone="info">
          O texto jurídico é de responsabilidade da NISSITECH: o sistema não redige nem aprova
          documentos sozinho. Depois de aprovada, uma versão não muda — para corrigir, crie a
          próxima versão. Aceites antigos continuam ligados à versão aceita.
        </Alert>
        {resource.isLoading && <LoadingState />}
        {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
        {resource.data && (
          <>
            <div className={styles.kpiGrid}>
              {resource.data.types.map((type) => (
                <Card key={type.type} title={type.label} titleId={`legal-type-${type.type}`}>
                  {type.published ? (
                    <p>
                      Versão {type.published.version} publicada em{' '}
                      {formatDate(type.published.published_at)}
                      <small className={styles.muted}>
                        {' '}
                        · vigente desde {formatDate(type.published.effective_from)}
                      </small>
                    </p>
                  ) : (
                    <p className={styles.muted}>
                      Nenhuma versão publicada: aceites deste documento ainda não são registrados.
                    </p>
                  )}
                </Card>
              ))}
            </div>

            <div className={styles.tableWrap}>
              <table className={styles.table}>
                <thead>
                  <tr>
                    <th scope="col">Documento</th>
                    <th scope="col">Situação</th>
                    <th scope="col">Vigência</th>
                    <th scope="col">Aceites</th>
                  </tr>
                </thead>
                <tbody>
                  {resource.data.documents.length === 0 && (
                    <tr>
                      <td colSpan={4} className={styles.muted}>
                        Nenhuma versão cadastrada.
                      </td>
                    </tr>
                  )}
                  {resource.data.documents.map((document) => (
                    <tr key={document.id}>
                      <td>
                        <Link to={`/admin/termos/${document.id}`}>
                          {document.type_label} · v{document.version}
                        </Link>
                        <small>{document.title}</small>
                      </td>
                      <td>{LEGAL_STATUS_LABELS[document.status]}</td>
                      <td>{formatDate(document.effective_from)}</td>
                      <td>{document.acceptances ?? 0}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {canManage ? (
              <LegalEditor document={null} />
            ) : (
              <p className={styles.muted}>
                Somente o proprietário do painel cria e publica documentos.
              </p>
            )}
          </>
        )}
      </div>
    </>
  )
}

/** Uma versão: texto, hash e ações conforme a situação. */
export function AdminLegalDocumentPage() {
  const { id = '' } = useParams()
  const { admin } = useAdminSession()
  const { notify } = useToast()
  const [refresh, setRefresh] = useState(0)
  const loader = useCallback((signal: AbortSignal) => fetchLegalDocument(id, signal), [id])
  const resource = useAdminResource(loader, refresh)
  const [reviewed, setReviewed] = useState(false)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState<string | null>(null)
  const [error, setError] = useState<ApiError | null>(null)
  const canManage = admin?.permissions.includes('manage_legal_documents') ?? false
  const document = resource.data

  async function run(name: string, action: () => Promise<unknown>, message: string) {
    setBusy(name)
    setError(null)
    try {
      await action()
      notify(message)
      setRefresh((value) => value + 1)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setBusy(null)
    }
  }

  return (
    <>
      <PageHeader
        title="Documento legal"
        subtitle="Texto, código de verificação e situação da versão"
      />
      <p>
        <Link to="/admin/termos">← Voltar para contratos e termos</Link>
      </p>
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {document && (
        <div className={styles.stack}>
          <Card
            title={`${document.type_label} · versão ${document.version}`}
            titleId="legal-doc-title"
            actions={<span className={styles.pill}>{LEGAL_STATUS_LABELS[document.status]}</span>}
          >
            <dl className={styles.facts}>
              <div>
                <dt>Título</dt>
                <dd>{document.title}</dd>
              </div>
              <div>
                <dt>Vigência</dt>
                <dd>{formatDate(document.effective_from)}</dd>
              </div>
              <div>
                <dt>Aprovado em</dt>
                <dd>{document.approved_at ? formatDateTime(document.approved_at) : '—'}</dd>
              </div>
              <div>
                <dt>Publicado em</dt>
                <dd>{document.published_at ? formatDateTime(document.published_at) : '—'}</dd>
              </div>
              <div>
                <dt>Código de verificação (SHA-256)</dt>
                <dd className={styles.mono}>{document.body_hash}</dd>
              </div>
              {document.approval_note && (
                <div>
                  <dt>Nota da aprovação</dt>
                  <dd>{document.approval_note}</dd>
                </div>
              )}
            </dl>
            {document.status !== 'draft' && <div className={styles.docBody}>{document.body}</div>}
          </Card>

          {error && <Alert tone="danger">{error.message}</Alert>}

          {canManage && document.status === 'draft' && (
            <>
              <LegalEditor document={document} onSaved={() => setRefresh((value) => value + 1)} />
              <Card title="Aprovar esta versão" titleId="legal-approve-title">
                <div className={styles.statusForm}>
                  <Checkbox
                    label="Revisei o texto completo desta versão"
                    description="Depois de aprovado, o texto não pode mais ser alterado."
                    checked={reviewed}
                    onChange={setReviewed}
                  />
                  <TextField
                    label="Nota da aprovação (opcional)"
                    value={note}
                    onChange={(event) => setNote(event.target.value)}
                  />
                  <Button
                    variant="success"
                    loading={busy === 'approve'}
                    disabled={!reviewed}
                    onClick={() =>
                      void run(
                        'approve',
                        () => approveLegalDocument(document.id, note),
                        'Versão aprovada.',
                      )
                    }
                  >
                    Aprovar versão
                  </Button>
                </div>
              </Card>
            </>
          )}

          {canManage && document.status === 'approved' && (
            <Card title="Publicar" titleId="legal-publish-title">
              <p className={styles.muted}>
                A versão publicada passa a ser exigida nas novas contratações. A versão anterior do
                mesmo tipo é substituída; aceites antigos continuam válidos para a versão aceita.
              </p>
              <Button
                variant="success"
                loading={busy === 'publish'}
                onClick={() =>
                  void run('publish', () => publishLegalDocument(document.id), 'Versão publicada.')
                }
              >
                Publicar versão {document.version}
              </Button>
            </Card>
          )}
        </div>
      )}
    </>
  )
}

function LegalEditor({
  document,
  onSaved,
}: {
  document: LegalDocumentSummary | null
  onSaved?(): void
}) {
  const { notify } = useToast()
  const navigate = useNavigate()
  const [type, setType] = useState<LegalType>(document?.type ?? 'terms_of_use')
  const [title, setTitle] = useState(document?.title ?? '')
  const [body, setBody] = useState(document?.body ?? '')
  const [effectiveFrom, setEffectiveFrom] = useState(document?.effective_from ?? '')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    try {
      const saved = await saveLegalDraft(document?.id ?? null, {
        type,
        title,
        body,
        effective_from: effectiveFrom,
      })
      notify(document ? 'Rascunho salvo.' : 'Rascunho criado.')
      if (document) onSaved?.()
      else void navigate(`/admin/termos/${saved.id}`)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card
      title={document ? 'Editar rascunho' : 'Nova versão (rascunho)'}
      titleId={document ? 'legal-edit-title' : 'legal-new-title'}
    >
      <form className={styles.statusForm} onSubmit={submit} noValidate>
        <div className={styles.formGrid}>
          {!document && (
            <SelectField
              label="Documento"
              options={TYPE_OPTIONS}
              value={type}
              onChange={(value) => setType(value as LegalType)}
            />
          )}
          <TextField
            label="Título"
            value={title}
            error={error?.fieldError('title')}
            onChange={(event) => setTitle(event.target.value)}
          />
          <TextField
            label="Início da vigência"
            type="date"
            value={effectiveFrom}
            error={error?.fieldError('effective_from')}
            onChange={(event) => setEffectiveFrom(event.target.value)}
          />
        </div>
        <label className={styles.muted} htmlFor={document ? 'legal-body-edit' : 'legal-body-new'}>
          Texto completo
        </label>
        <textarea
          id={document ? 'legal-body-edit' : 'legal-body-new'}
          className={styles.textarea}
          value={body}
          onChange={(event) => setBody(event.target.value)}
          aria-invalid={error?.fieldError('body') ? true : undefined}
        />
        {error?.fieldError('body') && <Alert tone="danger">{error.fieldError('body')}</Alert>}
        {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
        <Button type="submit" loading={saving}>
          {document ? 'Salvar rascunho' : 'Criar rascunho'}
        </Button>
      </form>
    </Card>
  )
}
