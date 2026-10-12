import styles from './CheckboxChips.module.css'

export interface CheckboxChipOption<T extends string> {
  value: T
  label: string
}

interface CheckboxChipsProps<T extends string> {
  legend: string
  options: CheckboxChipOption<T>[]
  values: T[]
  onChange(values: T[]): void
  error?: string
}

/** Seleção múltipla em chips (checkboxes nativos, acessíveis por teclado). */
export function CheckboxChips<T extends string>({
  legend,
  options,
  values,
  onChange,
  error,
}: CheckboxChipsProps<T>) {
  function toggle(value: T, checked: boolean) {
    onChange(checked ? [...values, value] : values.filter((item) => item !== value))
  }

  return (
    <fieldset className={styles.group}>
      <legend className={styles.legend}>{legend}</legend>
      <div className={styles.options}>
        {options.map((option) => (
          <label key={option.value} className={styles.chip}>
            <input
              type="checkbox"
              className={styles.input}
              checked={values.includes(option.value)}
              onChange={(event) => toggle(option.value, event.target.checked)}
            />
            <span className={styles.label}>{option.label}</span>
          </label>
        ))}
      </div>
      {error && (
        <p className={styles.error} role="alert">
          {error}
        </p>
      )}
    </fieldset>
  )
}
