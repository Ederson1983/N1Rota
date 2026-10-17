import { useId } from 'react'
import styles from './Evaluation.module.css'

interface StarRatingProps {
  legend: string
  name: string
  value: number
  onChange(value: number): void
  error?: string
}

const LEVELS = [1, 2, 3, 4, 5] as const

/** Nota de 1 a 5 com semântica de radio group (teclado e leitores de tela). */
export function StarRating({ legend, name, value, onChange, error }: StarRatingProps) {
  const errorId = useId()

  return (
    <fieldset className={styles.stars} aria-describedby={error ? errorId : undefined}>
      <legend className={styles.legend}>{legend}</legend>
      <div className={styles.starRow}>
        {LEVELS.map((level) => (
          <label key={level} className={styles.star} data-filled={level <= value || undefined}>
            <input
              type="radio"
              name={name}
              value={level}
              checked={value === level}
              onChange={() => onChange(level)}
              className={styles.starInput}
              aria-label={`${level} de 5 estrela${level > 1 ? 's' : ''}`}
            />
            <span aria-hidden="true">★</span>
          </label>
        ))}
      </div>
      {error && (
        <p id={errorId} className={styles.error}>
          {error}
        </p>
      )}
    </fieldset>
  )
}
