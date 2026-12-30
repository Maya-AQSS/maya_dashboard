import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { NotificationRule } from '../types/notificationRule'
import { NotificationRuleForm } from './NotificationRuleForm'

vi.mock('@ceedcv-maya/shared-i18n-react', () => ({ useLocale: () => ({ t: (key: string) => key }) }))
vi.mock('./ConditionBuilder', () => ({ ConditionBuilder: () => <div data-testid="conditions" /> }))
vi.mock('./CronSchedulePicker', () => ({ CronSchedulePicker: () => null }))
vi.mock('./AlertAudienceFields', () => ({ AlertAudienceFields: () => null }))

const seeded = {
  id: 1,
  evaluator_key: 'logs.error_spike',
  source_app: 'maya-logs',
  name: 'Pico de errores',
  description: null,
  params: { threshold: 50 },
  conditions: null,
  schedule_cron: '*/15 * * * *',
  severity: 'high',
  enabled: true,
  notify_all: true,
} as unknown as NotificationRule

describe('NotificationRuleForm', () => {
  const onSubmit = vi.fn().mockResolvedValue(undefined)

  beforeEach(() => onSubmit.mockClear())

  it('al editar una regla conserva su evaluador y sus parámetros', async () => {
    const { container } = render(<NotificationRuleForm initial={seeded} onSubmit={onSubmit} onCancel={vi.fn()} />)

    expect(screen.queryByTestId('conditions')).toBeNull()
    fireEvent.submit(container.querySelector('form')!)

    await waitFor(() => expect(onSubmit).toHaveBeenCalledOnce())
    expect(onSubmit.mock.calls[0][0]).toMatchObject({ evaluator_key: 'logs.error_spike', params: { threshold: 50 } })
  })

  it('una regla nueva usa el evaluador genérico con sus condiciones', async () => {
    const { container } = render(<NotificationRuleForm onSubmit={onSubmit} onCancel={vi.fn()} />)

    expect(screen.getByTestId('conditions')).toBeTruthy()
    fireEvent.change(container.querySelector('input')!, { target: { value: 'Nueva' } })
    fireEvent.submit(container.querySelector('form')!)

    await waitFor(() => expect(onSubmit).toHaveBeenCalledOnce())
    expect(onSubmit.mock.calls[0][0]).toMatchObject({ evaluator_key: 'dms.generic_condition', params: {} })
  })
})
