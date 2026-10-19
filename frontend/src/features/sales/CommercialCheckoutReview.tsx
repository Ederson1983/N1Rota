import { useState, type FormEvent } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/Field'
import type { CheckoutPaymentInput } from './salesApi'
import styles from './Funnel.module.css'

export function CommercialCheckoutReview({
  busy,
  onPay,
}: {
  busy: boolean
  onPay: (payment: CheckoutPaymentInput) => Promise<void>
}) {
  const [method, setMethod] = useState<'credit_card' | 'pix'>('credit_card')
  const [document, setDocument] = useState('')
  const [accepted, setAccepted] = useState(false)
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (accepted)
      void onPay({
        payment_method: method,
        document: document.replace(/\D/g, ''),
        accept_terms: true,
      })
  }
  return (
    <form className={styles.form} onSubmit={submit}>
      <SelectField<'credit_card' | 'pix'>
        label="Forma de pagamento"
        value={method}
        onChange={setMethod}
        options={[
          { value: 'credit_card', label: 'Cartão de crédito recorrente' },
          { value: 'pix', label: 'Pix mensal manual' },
        ]}
      />
      <TextField
        label="CPF ou CNPJ do pagador"
        value={document}
        onChange={(event) => setDocument(event.target.value)}
        inputMode="numeric"
        required
        autoComplete="off"
        hint="Enviado ao Asaas para processar o pagamento, sem gravação no cadastro do N1Rota."
      />
      <p>
        {method === 'credit_card'
          ? 'Mensalidade com renovação automática no cartão. Você informa os dados do cartão somente na página segura do Asaas.'
          : 'Mensalidade por Pix com pagamento manual a cada mês. Não é Pix Automático.'}
      </p>
      <p>
        Sem fidelidade. A primeira mensalidade vence na contratação; as seguintes vencem mensalmente
        na data de referência. O acesso inicial depende do primeiro pagamento confirmado e da
        validação do e-mail.
      </p>
      <p>
        Nas renovações, há tolerância de 7 dias após o vencimento, com acesso completo. Depois,
        ficam disponíveis consulta e exportação, com operações de escrita suspensas até confirmação
        do pagamento.
      </p>
      <p>
        Você pode cancelar sem multa, preservando o período pago, na tela Assinatura ou pelo
        atendimento. Nas contratações online, o direito de arrependimento de 7 dias observa o marco
        legal aplicável de assinatura ou recebimento do serviço. O botão do sistema não limita
        pedidos legítimos pelo atendimento.
      </p>
      <p>
        Cancelamento, arrependimento e restituição: nissilab.tech@gmail.com. A Nissitech recebe e
        confirma a solicitação e providencia a restituição devida, processada pelo Asaas. O crédito
        no meio de pagamento depende do processamento financeiro; não há promessa de crédito
        instantâneo ou reembolso fora das hipóteses legais e contratuais.
      </p>
      <p>
        Leia:{' '}
        <a href="/documentos/terms_of_use" target="_blank" rel="noopener noreferrer">
          Termos de Uso
        </a>{' '}
        ·{' '}
        <a href="/documentos/subscription_contract" target="_blank" rel="noopener noreferrer">
          Contrato de Assinatura
        </a>{' '}
        ·{' '}
        <a href="/documentos/privacy_policy" target="_blank" rel="noopener noreferrer">
          Política de Privacidade
        </a>
        .
      </p>
      <label>
        <input
          type="checkbox"
          checked={accepted}
          onChange={(event) => setAccepted(event.target.checked)}
          required
        />{' '}
        Li e aceito os três documentos apresentados para esta contratação.
      </label>
      <Button
        type="submit"
        loading={busy}
        disabled={!accepted || ![11, 14].includes(document.replace(/\D/g, '').length)}
      >
        Continuar no Asaas
      </Button>
    </form>
  )
}
