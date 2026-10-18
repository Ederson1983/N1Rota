import logotype from '../../assets/brand/nissitech-logotype.webp'
import symbol from '../../assets/brand/nissitech-symbol.webp'

/*
 * Marca institucional da Nissitech (recortes do arquivo oficial, fundo
 * removido sem redesenho). O símbolo N faz o papel da primeira letra
 * ([N]ISSITECH). Só nas áreas da empresa (painel); o app do
 * motorista usa a marca do produto N1Rota.
 */
export function NissitechLockup() {
  return <img src={logotype} alt="NISSITECH" width={177} height={28} />
}

export function NissitechSymbol() {
  return <img src={symbol} alt="" aria-hidden="true" width={16} height={16} />
}
