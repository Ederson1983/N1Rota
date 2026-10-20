import { useState } from 'react'
import { Checkbox } from '../../components/ui/Checkbox'
import styles from './auth.module.css'

/**
 * "Lembrar meus dados neste dispositivo": guarda SOMENTE o e-mail deste
 * perfil no navegador, para preencher o campo no próximo acesso. Senha e
 * tokens nunca passam por aqui (a senha fica com o gerenciador de senhas do
 * navegador, via autocomplete). Não mantém sessão: a regra de 30 minutos sem
 * uso continua valendo. Motorista e painel têm chaves independentes.
 */
export type LoginProfile = 'driver' | 'admin'

const KEYS: Record<LoginProfile, string> = {
  driver: 'n1rota:remember-login:driver',
  admin: 'n1rota:remember-login:admin',
}

const EMAIL_PATTERN = /^[^\s@]{1,64}@[^\s@]{1,190}$/

export function readRememberedEmail(profile: LoginProfile): string | null {
  try {
    const raw = localStorage.getItem(KEYS[profile])
    const email = raw === null ? null : (JSON.parse(raw) as { email?: unknown }).email
    return typeof email === 'string' && EMAIL_PATTERN.test(email) ? email : null
  } catch {
    return null
  }
}

function saveRememberedEmail(profile: LoginProfile, email: string): void {
  const normalized = email.trim().toLowerCase()
  if (!EMAIL_PATTERN.test(normalized)) return
  try {
    localStorage.setItem(KEYS[profile], JSON.stringify({ email: normalized }))
  } catch {
    // Sem armazenamento (navegação privada): nada é lembrado.
  }
}

function forgetRememberedEmail(profile: LoginProfile): void {
  try {
    localStorage.removeItem(KEYS[profile])
  } catch {
    // Sem armazenamento: nada a remover.
  }
}

/** Estado da opção e do e-mail inicial de uma tela de login. */
export function useRememberedLogin(profile: LoginProfile) {
  const [initialEmail] = useState(() => readRememberedEmail(profile))
  const [remember, setRememberState] = useState(initialEmail !== null)

  function setRemember(checked: boolean) {
    setRememberState(checked)
    // Desmarcar apaga na hora o e-mail lembrado deste perfil.
    if (!checked) forgetRememberedEmail(profile)
  }

  /** Após um login bem-sucedido: guarda o e-mail (marcado) ou garante que nada fica. */
  function onSignedIn(email: string) {
    if (remember) saveRememberedEmail(profile, email)
    else forgetRememberedEmail(profile)
  }

  return { initialEmail: initialEmail ?? '', remember, setRemember, onSignedIn }
}

export function RememberLoginOption({
  compact = false,
  checked,
  onChange,
}: {
  /** Versão simplificada do motorista; o painel mantém sua apresentação existente. */
  compact?: boolean
  checked: boolean
  onChange(checked: boolean): void
}) {
  // Nome acessível curto; a explicação fica fora do rótulo.
  return (
    <div className={compact ? styles.rememberEmail : undefined}>
      <Checkbox
        label={compact ? 'Lembrar meu e-mail' : 'Lembrar meus dados neste dispositivo'}
        checked={checked}
        onChange={onChange}
      />
      {!compact && (
        <p className={styles.hint}>
          Guarda só o seu e-mail neste navegador. A senha pode ser salva pelo próprio navegador; a
          sessão continua terminando após 30 minutos sem uso.
        </p>
      )}
    </div>
  )
}
