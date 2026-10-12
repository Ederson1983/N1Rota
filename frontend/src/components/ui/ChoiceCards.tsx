import { useId } from 'react'
import { Icon, type IconName } from '../icons/Icon'
import styles from './ChoiceCards.module.css'

export interface Choice<T extends string> {
  value: T
  label: string
  description?: string
  icon?: IconName
}

interface ChoiceCardsProps<T extends string> {
  legend: string
  name: string
  choices: Choice<T>[]
  value: T
  onChange(value: T): void
  error?: string
}

/**
 * Grupo de opções em cartões (seleção de perfil do setup original), com
 * semântica de radio group para teclado e leitores de tela.
 */
export function ChoiceCards<T extends string>({
  legend,
  name,
  choices,
  value,
  onChange,
  error,
}: ChoiceCardsProps<T>) {
  const errorId = useId()

  return (
    <fieldset className={styles.group} aria-describedby={error ? errorId : undefined}>
      <legend className={styles.legend}>{legend}</legend>
      <div className={styles.options}>
        {choices.map((choice) => (
          <label key={choice.value} className={styles.option}>
            <input
              className={styles.input}
              type="radio"
              name={name}
              value={choice.value}
              checked={value === choice.value}
              onChange={() => onChange(choice.value)}
            />
            <span className={styles.card}>
              {choice.icon && (
                <span className={styles.icon}>
                  <Icon name={choice.icon} size={22} />
                </span>
              )}
              <span className={styles.label}>{choice.label}</span>
              {choice.description && (
                <span className={styles.description}>{choice.description}</span>
              )}
            </span>
          </label>
        ))}
      </div>
      {error && (
        <p className={styles.error} id={errorId} role="alert">
          {error}
        </p>
      )}
    </fieldset>
  )
}
