import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it } from 'vitest'
import { PasswordField } from './Field'

describe('PasswordField', () => {
  it('começa oculto, alterna por clique e teclado, e cada campo é independente', async () => {
    const user = userEvent.setup()
    render(
      <form>
        <PasswordField label="Senha" name="password" autoComplete="new-password" />
        <PasswordField
          label="Confirme a senha"
          name="password_confirmation"
          autoComplete="new-password"
        />
      </form>,
    )
    const password = screen.getByLabelText('Senha')
    const confirmation = screen.getByLabelText('Confirme a senha')
    expect(password).toHaveAttribute('type', 'password')
    expect(confirmation).toHaveAttribute('type', 'password')
    // O preenchimento automático continua o mesmo.
    expect(password).toHaveAttribute('autocomplete', 'new-password')
    expect(password).toHaveAttribute('name', 'password')

    const toggle = screen.getByRole('button', { name: 'Mostrar senha' })
    expect(toggle).toHaveAttribute('type', 'button')
    expect(toggle).toHaveAttribute('aria-pressed', 'false')
    await user.click(toggle)
    expect(password).toHaveAttribute('type', 'text')
    expect(confirmation).toHaveAttribute('type', 'password')
    expect(screen.getByRole('button', { name: 'Ocultar senha' })).toHaveAttribute(
      'aria-pressed',
      'true',
    )

    // Teclado: foco no botão do segundo campo e Enter.
    screen.getByRole('button', { name: 'Mostrar confirme a senha' }).focus()
    await user.keyboard('{Enter}')
    expect(confirmation).toHaveAttribute('type', 'text')

    await user.click(screen.getByRole('button', { name: 'Ocultar senha' }))
    expect(password).toHaveAttribute('type', 'password')
  })
})
