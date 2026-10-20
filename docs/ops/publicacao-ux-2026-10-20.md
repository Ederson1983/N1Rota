# Publicação isolada do frontend — 20/10/2026

Publicação coordenada autorizada pelo proprietário após a validação local de
50/50 cenários de interface e 18/18 testes React. Relatório consolidado no
Nissitech-Site: `docs/refinamento-ux-2026-10-20/PUBLICACAO.md`.

O deploy integral não deve ser usado nesta rodada: ele executa migrations e
recria serviços que não fazem parte do escopo. O Compose passa a aceitar
`N1ROTA_WEB_VERSION`, com fallback à versão geral já existente. Essa mudança
operacional permite manter app, worker, scheduler e PostgreSQL exatamente como
estão e trocar apenas a imagem web com `up -d --no-deps --no-build --wait web`.
Não muda configurações da aplicação, credenciais, rede, nginx ou dados.

Em produção, `N1ROTA_VERSION` permanece na versão anterior e somente
`N1ROTA_WEB_VERSION` recebe o commit do frontend. Em um futuro deploy integral,
essa versão específica deverá ser atualizada ou removida conscientemente para
acompanhar a nova versão geral; não executar esse deploy nesta rodada.

Antes da troca são guardados a imagem web anterior, o build estático, as
configurações afetadas e um script individual de reversão. A reversão restaura
o ambiente Compose anterior e recria somente web pela imagem preservada.
Não restaura banco nem recria os processos Laravel.

O primeiro build isolado detectou que o teste Axe importava uma dependência da
pasta vizinha do site. A dependência de desenvolvimento `@axe-core/playwright`
4.13.0 foi declarada no próprio frontend, e o teste passou a usar esse pacote.
Essa correção de empacotamento não altera o JavaScript da aplicação.

Mantêm-se Asaas ativo, cobranças e enforcement habilitados, plano de R$ 29,90,
regras de sessão e documentos jurídicos. Por decisão do proprietário, e-mails
permanecem com a configuração atual, sem testes de envio/recebimento e sem
alteração de SMTP, Brevo, filas, remetentes ou templates. A entrega será
acompanhada na utilização real; trata-se de limitação operacional conhecida.
