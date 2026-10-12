# ADR-0003 — Autenticação por sessão para o SPA React

- **Status:** aceita (resolve P02; pendência AUTH parcialmente)
- **Data:** 11/10/2026

## Decisão

- **Laravel Sanctum em modo SPA**: cookie de sessão `HttpOnly`, `SameSite=Lax`, `Secure` em produção,
  sessão criptografada e armazenada no PostgreSQL. **Nenhum token em `localStorage`.**
- **Mesma origem**: em desenvolvimento o Vite faz proxy de `/api` e `/sanctum`; em produção, SPA e API sob o
  mesmo domínio (ou subdomínios same-site). Não há CORS aberto.
- **CSRF**: cookie `XSRF-TOKEN` + header `X-XSRF-TOKEN` em toda requisição que altera estado; renovação
  automática única em caso de 419.
- **Origens stateful** em `SANCTUM_STATEFUL_DOMAINS`. Cadastro, login e logout exigem sessão stateful
  (`RequireStatefulSession`) e são recusados (403) antes de qualquer gravação para outras origens.
- **Sessão**: ID regenerado no login/cadastro; invalidada e token CSRF renovado no logout.
- **Login**: mensagem única "E-mail ou senha incorretos." para e-mail inexistente, senha errada e conta
  suspensa; limite de 5 tentativas/minuto por e-mail+IP; cadastro limitado a 10/hora por IP.
- **Senha**: bcrypt (custo 12), mínimo de 8 caracteres com letras e números (`config/n1rota.php`).

## Pendente (AUTH)

Verificação de e-mail, recuperação de senha, MFA administrativo, expiração absoluta de sessão e checagem
de senhas vazadas (exige serviço externo — avaliar LGPD). O cadastro informa e-mail já cadastrado (422),
o que permite enumeração; mitigação depende do fluxo de verificação por e-mail.
