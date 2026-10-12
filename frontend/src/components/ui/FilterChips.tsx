import styles from './FilterChips.module.css'

export interface ChipOption<T extends string> {
  value: T
  label: string
}

interface FilterChipsProps<T extends string> {
  label: string
  options: ChipOption<T>[]
  value: T | null
  /** Rótulo da opção "sem filtro". */
  allLabel: string
  onChange(value: T | null): void
}

/** Filtro de seleção única em chips roláveis (botões com aria-pressed). */
export function FilterChips<T extends string>({
  label,
  options,
  value,
  allLabel,
  onChange,
}: FilterChipsProps<T>) {
  const all: ChipOption<T | 'all'>[] = [{ value: 'all', label: allLabel }, ...options]

  return (
    <div className={styles.chips} role="group" aria-label={label}>
      {all.map((option) => {
        const selected = option.value === 'all' ? value === null : option.value === value

        return (
          <button
            key={option.value}
            type="button"
            className={styles.chip}
            aria-pressed={selected}
            onClick={() => onChange(option.value === 'all' ? null : (option.value as T))}
          >
            {option.label}
          </button>
        )
      })}
    </div>
  )
}
