import { useCallback, useState, type FormEvent } from 'react'
import { Link, useLocation, useNavigate, useParams } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { SelectField, TextField } from '../../components/ui/Field'
import fieldStyles from '../../components/ui/Field.module.css'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import { useApiResource } from '../../lib/hooks/useApiResource'
import {
  attachmentUrl,
  closeTicket,
  fetchTicket,
  fetchTickets,
  openTicket,
  replyTicket,
  requestContact,
  type SupportKind,
  type TeamStatus,
} from './supportApi'
import styles from './SupportPage.module.css'

/**
 * Ajuda e suporte do titular. O protocolo e as mensagens ficam no N1Rota; a equipe Nissitech
 * acompanha pela Central e a resposta aparece aqui, no mesmo protocolo.
 */

const KIND_LABELS: Record<SupportKind, string> = {
  bug: 'Algo não funciona',
  question: 'Dúvida',
  request: 'Pedido ou sugestão',
  contact: 'Pedido de contato',
}
const TEAM_LABELS: Record<TeamStatus, string> = {
  open: 'Recebido',
  in_progress: 'Em atendimento',
  waiting_customer: 'Aguardando sua resposta',
  resolved: 'Resolvido',
  closed: 'Encerrado',
}
const when = (iso: string) => new Date(iso).toLocaleString('pt-BR')
const errorText = (e: unknown, fallback: string) =>
  e instanceof ApiError ? (Object.values(e.fields)[0]?.[0] ?? e.message) : fallback

/** Tamanho legível (KB/MB) para a lista de anexos. */
function fileSize(bytes: number): string {
  return bytes >= 1024 * 1024 ? `${(bytes / (1024 * 1024)).toFixed(1).replace('.', ',')} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

export function SupportPage() {
  const [invalidation, setInvalidation] = useState(0)
  const loader = useCallback((signal: AbortSignal) => fetchTickets(signal), [])
  const tickets = useApiResource(loader, invalidation)
  const [panel, setPanel] = useState<'ticket' | 'contact' | null>(null)

  return (
    <>
      <PageHeader
        title="Ajuda e suporte"
        subtitle="Conte o que aconteceu. A equipe Nissitech responde neste mesmo protocolo."
        actions={
          <div className={styles.actions}>
            <Button icon="plus" onClick={() => setPanel('ticket')}>
              Abrir protocolo
            </Button>
            <Button variant="ghost" onClick={() => setPanel('contact')}>
              Pedir contato
            </Button>
          </div>
        }
      />
      {panel === 'ticket' && (
        <NewTicketForm
          onDone={() => {
            setPanel(null)
            setInvalidation((n) => n + 1)
          }}
          onClose={() => setPanel(null)}
        />
      )}
      {panel === 'contact' && (
        <ContactForm
          onDone={() => {
            setPanel(null)
            setInvalidation((n) => n + 1)
          }}
          onClose={() => setPanel(null)}
        />
      )}
      <Card title="Seus protocolos" titleId="protocolos">
        {tickets.isLoading && <LoadingState label="Carregando protocolos…" />}
        {tickets.error && <ErrorState error={tickets.error} onRetry={tickets.reload} />}
        {tickets.data && tickets.data.length === 0 && (
          <EmptyState
            icon="alert"
            title="Nenhum protocolo ainda"
            description="Quando você abrir um protocolo, ele aparece aqui com o andamento."
          />
        )}
        {tickets.data && tickets.data.length > 0 && (
          <ul className={styles.list} aria-labelledby="protocolos">
            {tickets.data.map((t) => (
              <li key={t.id}>
                <Link to={`/suporte/${t.id}`} className={styles.item}>
                  <strong>{t.subject}</strong>
                  <span className={styles.meta}>
                    {t.protocol} · {KIND_LABELS[t.kind]} ·{' '}
                    {t.status === 'closed' ? 'Encerrado por você' : TEAM_LABELS[t.team_status]}
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  )
}

function NewTicketForm({ onDone, onClose }: { onDone: () => void; onClose: () => void }) {
  const location = useLocation()
  const [kind, setKind] = useState<'bug' | 'question' | 'request'>('bug')
  const [subject, setSubject] = useState('')
  const [message, setMessage] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const navigate = useNavigate()
  const submit = async (event: FormEvent) => {
    event.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const ticket = await openTicket({
        kind,
        subject,
        message,
        origin_reference: (location.state as { from?: string } | null)?.from ?? undefined,
      })
      onDone()
      navigate(`/suporte/${ticket.id}`)
    } catch (e) {
      setError(errorText(e, 'Não foi possível abrir o protocolo. Tente de novo.'))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card title="Novo protocolo" titleId="novo-protocolo">
      <form className={styles.form} onSubmit={submit} noValidate aria-labelledby="novo-protocolo">
        {error && <Alert tone="danger">{error}</Alert>}
        <SelectField
          label="Tipo"
          value={kind}
          onChange={(value) => setKind(value)}
          options={[
            { value: 'bug', label: KIND_LABELS.bug },
            { value: 'question', label: KIND_LABELS.question },
            { value: 'request', label: KIND_LABELS.request },
          ]}
        />
        <TextField
          label="Assunto"
          value={subject}
          maxLength={200}
          onChange={(e) => setSubject(e.target.value)}
          required
        />
        <MessageField
          id="novo-mensagem"
          label="O que aconteceu?"
          value={message}
          onChange={setMessage}
        />
        <div className={styles.actions}>
          <Button
            type="submit"
            loading={busy}
            disabled={subject.trim() === '' || message.trim() === ''}
          >
            Enviar
          </Button>
          <Button variant="ghost" onClick={onClose}>
            Cancelar
          </Button>
        </div>
      </form>
    </Card>
  )
}

function ContactForm({ onDone, onClose }: { onDone: () => void; onClose: () => void }) {
  const [channel, setChannel] = useState<'email' | 'phone' | 'whatsapp'>('whatsapp')
  const [value, setValue] = useState('')
  const [subject, setSubject] = useState('')
  const [message, setMessage] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const submit = async (event: FormEvent) => {
    event.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await requestContact({ channel, value, subject, message })
      onDone()
    } catch (e) {
      setError(errorText(e, 'Não foi possível registrar o pedido. Tente de novo.'))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card title="Pedir contato da equipe" titleId="pedir-contato">
      <form className={styles.form} onSubmit={submit} noValidate aria-labelledby="pedir-contato">
        {error && <Alert tone="danger">{error}</Alert>}
        <SelectField
          label="Como prefere ser contatado"
          value={channel}
          onChange={(v) => setChannel(v)}
          options={[
            { value: 'whatsapp', label: 'WhatsApp' },
            { value: 'phone', label: 'Telefone' },
            { value: 'email', label: 'E-mail' },
          ]}
        />
        <TextField
          label={channel === 'email' ? 'E-mail' : 'Número com DDD'}
          value={value}
          onChange={(e) => setValue(e.target.value)}
          required
        />
        <TextField
          label="Assunto"
          value={subject}
          maxLength={200}
          onChange={(e) => setSubject(e.target.value)}
          required
        />
        <MessageField
          id="contato-mensagem"
          label="Mensagem"
          value={message}
          onChange={setMessage}
          max={2000}
        />
        <div className={styles.actions}>
          <Button
            type="submit"
            loading={busy}
            disabled={value.trim() === '' || subject.trim() === '' || message.trim() === ''}
          >
            Pedir contato
          </Button>
          <Button variant="ghost" onClick={onClose}>
            Cancelar
          </Button>
        </div>
      </form>
    </Card>
  )
}

export function SupportTicketPage() {
  const { id = '' } = useParams()
  const [invalidation, setInvalidation] = useState(0)
  const loader = useCallback((signal: AbortSignal) => fetchTicket(id, signal), [id])
  const ticket = useApiResource(loader, invalidation)
  const [reply, setReply] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const send = async (event: FormEvent) => {
    event.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await replyTicket(id, reply)
      setReply('')
      setInvalidation((n) => n + 1)
    } catch (e) {
      setError(
        errorText(e, 'A mensagem não foi enviada. O texto continua aqui para tentar de novo.'),
      )
    } finally {
      setBusy(false)
    }
  }
  const close = async () => {
    setBusy(true)
    try {
      await closeTicket(id)
      setInvalidation((n) => n + 1)
    } catch (e) {
      setError(errorText(e, 'Não foi possível encerrar agora.'))
    } finally {
      setBusy(false)
    }
  }
  if (ticket.isLoading) return <LoadingState label="Carregando protocolo…" />
  if (ticket.error) return <ErrorState error={ticket.error} onRetry={ticket.reload} />
  const t = ticket.data
  if (!t) return null
  return (
    <>
      <PageHeader
        title={t.subject}
        subtitle={`${t.protocol} · ${KIND_LABELS[t.kind]} · ${t.status === 'closed' ? 'Encerrado por você' : TEAM_LABELS[t.team_status]}`}
        actions={
          <Link to="/suporte" className={styles.back}>
            ← Voltar aos protocolos
          </Link>
        }
      />
      {t.team_status === 'waiting_customer' && t.status === 'open' && (
        <Alert tone="warning">A equipe aguarda sua resposta.</Alert>
      )}
      <Card title="Conversa" titleId="conversa">
        <ol className={styles.messages} aria-labelledby="conversa">
          {t.messages.map((m) => (
            <li key={m.id} className={m.author === 'team' ? styles.team : styles.customer}>
              <span className={styles.meta}>
                {m.author === 'team' ? `${m.author_name ?? 'Equipe'} · Equipe Nissitech` : 'Você'} ·{' '}
                {when(m.created_at)}
              </span>
              <p className={styles.body}>{m.body}</p>
              {m.attachments && m.attachments.length > 0 && (
                <ul className={styles.attachments} aria-label="Anexos da mensagem">
                  {m.attachments.map((a) => (
                    <li key={a.id}>
                      {a.status === 'available' ? (
                        <a href={attachmentUrl(t.id, a.id)} download={a.name}>
                          {a.name}
                        </a>
                      ) : (
                        <span>{a.name}</span>
                      )}{' '}
                      <span className={styles.meta}>
                        {fileSize(a.size)}
                        {a.status === 'processing' ? ' · em preparação' : a.status === 'unavailable' ? ' · indisponível' : ''}
                      </span>
                    </li>
                  ))}
                </ul>
              )}
            </li>
          ))}
        </ol>
        {t.status === 'open' ? (
          <form className={styles.form} onSubmit={send} noValidate aria-label="Responder">
            {error && <Alert tone="danger">{error}</Alert>}
            <MessageField id="resposta" label="Sua resposta" value={reply} onChange={setReply} />
            <div className={styles.actions}>
              <Button type="submit" loading={busy} disabled={reply.trim() === ''}>
                Enviar resposta
              </Button>
              <Button variant="ghost" onClick={() => void close()} disabled={busy}>
                Encerrar protocolo
              </Button>
            </div>
          </form>
        ) : (
          <p className={styles.meta}>Protocolo encerrado. Se precisar, abra um novo.</p>
        )}
      </Card>
    </>
  )
}

function MessageField({
  id,
  label,
  value,
  onChange,
  max = 5000,
}: {
  id: string
  label: string
  value: string
  onChange: (v: string) => void
  max?: number
}) {
  return (
    <div className={fieldStyles.field}>
      <label className={fieldStyles.label} htmlFor={id}>
        {label}
      </label>
      <textarea
        id={id}
        className={`${fieldStyles.input} ${styles.textarea}`}
        rows={5}
        maxLength={max}
        value={value}
        onChange={(e) => onChange(e.target.value)}
      />
    </div>
  )
}
