import { Button } from '../../components/ui/Button'
import styles from './AdminPages.module.css'

interface PaginationProps {
  page: number
  lastPage: number
  onChange(page: number): void
}

export function Pagination({ page, lastPage, onChange }: PaginationProps) {
  if (lastPage <= 1) return null

  return (
    <nav className={styles.pagination} aria-label="Paginação">
      <Button
        variant="ghost"
        icon="chevronLeft"
        disabled={page <= 1}
        onClick={() => onChange(page - 1)}
      >
        Anterior
      </Button>
      <span aria-current="page">
        Página {page} de {lastPage}
      </span>
      <Button variant="ghost" disabled={page >= lastPage} onClick={() => onChange(page + 1)}>
        Próxima
      </Button>
    </nav>
  )
}
