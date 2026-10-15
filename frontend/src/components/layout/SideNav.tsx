import { NavLink } from 'react-router'
import { Icon } from '../icons/Icon'
import type { NavSection } from './navigation'
import styles from './SideNav.module.css'

interface SideNavProps {
  sections: NavSection[]
  onNavigate?: () => void
  /** Na gaveta: a navegação substitui a entrada do histórico aberta por ela. */
  replace?: boolean
}

/** Navegação completa por módulos (sidebar no desktop, gaveta no celular). */
export function SideNav({ sections, onNavigate, replace = false }: SideNavProps) {
  return (
    <nav aria-label="Módulos" className={styles.nav}>
      {sections.map((section) => (
        <div key={section.title} className={styles.section}>
          <p className={styles.sectionTitle}>{section.title}</p>
          <ul className={styles.list}>
            {section.items.map((item) => (
              <li key={item.id}>
                {item.to ? (
                  <NavLink
                    to={item.to}
                    end
                    replace={replace}
                    onClick={onNavigate}
                    className={({ isActive }) =>
                      [styles.item, isActive && styles.active].filter(Boolean).join(' ')
                    }
                  >
                    <Icon name={item.icon} />
                    <span>{item.label}</span>
                  </NavLink>
                ) : (
                  <span className={`${styles.item} ${styles.disabled}`} aria-disabled="true">
                    <Icon name={item.icon} />
                    <span>{item.label}</span>
                    <span className={styles.soon}>Em breve</span>
                  </span>
                )}
              </li>
            ))}
          </ul>
        </div>
      ))}
    </nav>
  )
}
