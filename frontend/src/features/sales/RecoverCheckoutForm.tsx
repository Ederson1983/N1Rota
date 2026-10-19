import { useState, type FormEvent } from 'react'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import { Alert } from '../../components/ui/Alert'
import { recoverCheckout } from './salesApi'
import styles from './Funnel.module.css'

export function RecoverCheckoutForm() {
  const [email, setEmail] = useState('')
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setBusy(true)
    setMessage('')
    try {
      await recoverCheckout(email)
      setMessage(
        'Se houver uma contratação pendente, enviaremos as instruções ao e-mail informado.',
      )
    } catch {
      setMessage('Não foi possível enviar a solicitação agora. Tente novamente mais tarde.')
    } finally {
      setBusy(false)
    }
  }
  return (
    <form className={styles.form} onSubmit={submit}>
      <TextField
        label="E-mail da contratação"
        type="email"
        required
        value={email}
        onChange={(event) => setEmail(event.target.value)}
      />
      <Button type="submit" variant="ghost" loading={busy}>
        Recuperar contratação por e-mail
      </Button>
      {message && <Alert tone="info">{message}</Alert>}
    </form>
  )
}
