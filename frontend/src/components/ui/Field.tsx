import {
  useId,
  useState,
  type InputHTMLAttributes,
  type ReactNode,
  type Ref,
  type SelectHTMLAttributes,
} from 'react'
import { Icon } from '../icons/Icon'
import styles from './Field.module.css'

interface FieldShellProps {
  id: string
  label: string
  hint?: string
  error?: string
  children: ReactNode
}

function FieldShell({ id, label, hint, error, children }: FieldShellProps) {
  return (
    <div className={styles.field}>
      <label className={styles.label} htmlFor={id}>
        {label}
      </label>
      {children}
      {error ? (
        <p className={styles.error} id={`${id}-error`} role="alert">
          {error}
        </p>
      ) : (
        hint && (
          <p className={styles.hint} id={`${id}-hint`}>
            {hint}
          </p>
        )
      )}
    </div>
  )
}

function describedBy(id: string, hint?: string, error?: string): string | undefined {
  if (error) return `${id}-error`
  if (hint) return `${id}-hint`
  return undefined
}

interface TextFieldProps extends Omit<InputHTMLAttributes<HTMLInputElement>, 'id'> {
  label: string
  hint?: string
  error?: string
  /** Prefixo visual (ex.: "R$"). */
  prefix?: string
  ref?: Ref<HTMLInputElement>
}

export function TextField({
  label,
  hint,
  error,
  prefix,
  className,
  ref,
  ...inputProps
}: TextFieldProps) {
  const id = useId()

  return (
    <FieldShell id={id} label={label} hint={hint} error={error}>
      <div className={[styles.control, prefix && styles.withPrefix].filter(Boolean).join(' ')}>
        {prefix && (
          <span className={styles.prefix} aria-hidden="true">
            {prefix}
          </span>
        )}
        <input
          ref={ref}
          id={id}
          className={[styles.input, className].filter(Boolean).join(' ')}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy(id, hint, error)}
          {...inputProps}
        />
      </div>
    </FieldShell>
  )
}

type PasswordFieldProps = Omit<TextFieldProps, 'type' | 'prefix'>

/**
 * Campo de senha com botão "mostrar/ocultar". Começa oculta; o botão só troca
 * o type do próprio campo (nada é enviado, registrado ou guardado). name e
 * autocomplete continuam os mesmos: o preenchimento automático não muda.
 */
export function PasswordField({
  label,
  hint,
  error,
  className,
  ref,
  ...inputProps
}: PasswordFieldProps) {
  const id = useId()
  const [visible, setVisible] = useState(false)

  return (
    <FieldShell id={id} label={label} hint={hint} error={error}>
      <div className={[styles.control, styles.withToggle].join(' ')}>
        <input
          ref={ref}
          id={id}
          className={[styles.input, className].filter(Boolean).join(' ')}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy(id, hint, error)}
          {...inputProps}
          type={visible ? 'text' : 'password'}
        />
        <button
          type="button"
          className={styles.toggle}
          aria-label={visible ? `Ocultar ${label.toLowerCase()}` : `Mostrar ${label.toLowerCase()}`}
          aria-pressed={visible}
          aria-controls={id}
          onClick={() => setVisible((current) => !current)}
        >
          <Icon name={visible ? 'eyeOff' : 'eye'} size={18} />
        </button>
      </div>
    </FieldShell>
  )
}

export interface SelectOption<T extends string> {
  value: T
  label: string
}

interface SelectFieldProps<T extends string> extends Omit<
  SelectHTMLAttributes<HTMLSelectElement>,
  'id' | 'onChange' | 'value'
> {
  label: string
  options: SelectOption<T>[]
  value: T
  onChange(value: T): void
  hint?: string
  error?: string
}

export function SelectField<T extends string>({
  label,
  options,
  value,
  onChange,
  hint,
  error,
  ...selectProps
}: SelectFieldProps<T>) {
  const id = useId()

  return (
    <FieldShell id={id} label={label} hint={hint} error={error}>
      <div className={styles.control}>
        <select
          id={id}
          className={[styles.input, styles.select].join(' ')}
          value={value}
          onChange={(event) => onChange(event.target.value as T)}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy(id, hint, error)}
          {...selectProps}
        >
          {options.map((option) => (
            <option key={option.value} value={option.value}>
              {option.label}
            </option>
          ))}
        </select>
      </div>
    </FieldShell>
  )
}
