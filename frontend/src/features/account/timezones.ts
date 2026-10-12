import type { SelectOption } from '../../components/ui/Field'

/** Fusos aceitos pelo backend (App\Domain\Tenancy\BrazilianTimezones). */
export const TIMEZONE_OPTIONS: SelectOption<string>[] = [
  { value: 'America/Sao_Paulo', label: 'Brasília — SP, RJ, MG, Sul, GO, DF' },
  { value: 'America/Bahia', label: 'Bahia' },
  { value: 'America/Fortaleza', label: 'Fortaleza — CE, RN, PB, PI, MA' },
  { value: 'America/Recife', label: 'Recife — PE' },
  { value: 'America/Maceio', label: 'Maceió — AL, SE' },
  { value: 'America/Belem', label: 'Belém — PA (leste), AP' },
  { value: 'America/Santarem', label: 'Santarém — PA (oeste)' },
  { value: 'America/Araguaina', label: 'Araguaína — TO' },
  { value: 'America/Campo_Grande', label: 'Campo Grande — MS (−1h)' },
  { value: 'America/Cuiaba', label: 'Cuiabá — MT (−1h)' },
  { value: 'America/Manaus', label: 'Manaus — AM (−1h)' },
  { value: 'America/Porto_Velho', label: 'Porto Velho — RO (−1h)' },
  { value: 'America/Boa_Vista', label: 'Boa Vista — RR (−1h)' },
  { value: 'America/Rio_Branco', label: 'Rio Branco — AC (−2h)' },
  { value: 'America/Eirunepe', label: 'Eirunepé — AM oeste (−2h)' },
  { value: 'America/Noronha', label: 'Fernando de Noronha (+1h)' },
]
