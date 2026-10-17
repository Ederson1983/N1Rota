import lockup from '../../assets/brand/nissitech-lockup.webp'
import symbol from '../../assets/brand/nissitech-symbol.webp'

/*
 * Marca institucional da Nissitech (recortes do arquivo oficial, fundo
 * removido sem redesenho). Só nas áreas da empresa (painel); o app do
 * motorista usa a marca do produto N1Rota.
 */
export function NissitechLockup() {
  return <img src={lockup} alt="NISSITECH — Soluções em Software" width={162} height={120} />
}

export function NissitechSymbol() {
  return <img src={symbol} alt="" aria-hidden="true" width={16} height={16} />
}
