import { Icon } from '../icons/Icon'
import styles from './Brand.module.css'

/**
 * Marca N1Rota no padrão do logotipo do Rota Livre: ícone em quadro âmbar e
 * a segunda parte do nome em âmbar ("Rota <span>Livre</span>" → "N1<span>Rota</span>").
 */
export function Brand({ size = 'md' }: { size?: 'md' | 'lg' }) {
  return (
    <span className={`${styles.brand} ${styles[size]}`}>
      <span className={styles.mark} aria-hidden="true">
        <Icon name="route" size={size === 'lg' ? 20 : 15} />
      </span>
      <span className={styles.name}>
        N1<span className={styles.accent}>Rota</span>
      </span>
    </span>
  )
}
