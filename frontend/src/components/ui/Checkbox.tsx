import { useId } from 'react'
import styles from './Checkbox.module.css'

interface CheckboxProps {
  label: string
  description?: string
  checked: boolean
  onChange(checked: boolean): void
}

export function Checkbox({ label, description, checked, onChange }: CheckboxProps) {
  const id = useId()

  return (
    <div className={styles.wrapper}>
      <input
        id={id}
        type="checkbox"
        className={styles.input}
        checked={checked}
        onChange={(event) => onChange(event.target.checked)}
        aria-describedby={description ? `${id}-description` : undefined}
      />
      <label htmlFor={id} className={styles.label}>
        <span className={styles.title}>{label}</span>
        {description && (
          <span id={`${id}-description`} className={styles.description}>
            {description}
          </span>
        )}
      </label>
    </div>
  )
}
