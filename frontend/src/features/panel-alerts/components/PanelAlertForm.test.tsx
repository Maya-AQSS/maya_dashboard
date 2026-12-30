import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import type { ComponentProps } from 'react'

vi.mock('@ceedcv-maya/shared-i18n-react', () => ({ useLocale: () => ({ t: (k: string) => k }) }))
vi.mock('@ceedcv-maya/shared-layout-react', () => ({ useDarkMode: () => ({ isDark: false }) }))
vi.mock('@ceedcv-maya/shared-editor-react', () => ({ MayaEditor: () => null }))
vi.mock('./AlertAudienceFields', () => ({ AlertAudienceFields: () => null }))
vi.mock('./CronSchedulePicker', () => ({
  CronSchedulePicker: ({ onChange }: { onChange: (cron: string) => void }) => (
    <button type="button" onClick={() => onChange('0 9 * * 1')}>cron</button>
  ),
}))
vi.mock('../../languages/useLanguages', () => ({
  useLanguages: () => ({
    languages: [{ code: 'es', name: 'Español', is_default: true }],
    defaultLocale: 'es',
    loading: false,
  }),
}))

import { toDatetimeLocalValue } from '@ceedcv-maya/shared-ui-react'
import type { PanelAlert } from '../types/panelAlert'
import { PanelAlertForm } from './PanelAlertForm'

const started: PanelAlert = {
  id: 7,
  text: 'Hola',
  default_locale: 'es',
  translations: { text: { es: 'Hola' }, action_label: { es: 'Ver' } },
  severity: 'low',
  action_label: 'Ver',
  action_url: null,
  // Con segundos: el campo de fecha solo llega al minuto.
  visible_from: '2020-01-01T09:00:03+00:00',
  visible_until: '2020-01-01T10:00:03+00:00',
  schedule_cron: null,
  duration_minutes: null,
  last_materialized_at: null,
  source: 'manual',
  created_by: 'u',
  created_at: '2020-01-01T09:00:00+00:00',
  updated_at: '2020-01-01T09:00:00+00:00',
  notify_all: true,
  audience_kind: null,
  academic_level: null,
  audience_study_type_id: null,
  audience_study_id: null,
  audience_module_id: null,
  audience_team_id: null,
}

type OnSubmit = ComponentProps<typeof PanelAlertForm>['onSubmit']

function setup(initial: PanelAlert = started) {
  const onSubmit = vi.fn<OnSubmit>().mockResolvedValue(undefined)
  const { container } = render(<PanelAlertForm initial={initial} onSubmit={onSubmit} onCancel={() => {}} />)
  const [from, until] = Array.from(container.querySelectorAll<HTMLInputElement>('input[type="datetime-local"]'))
  return { onSubmit, from, until, submit: () => fireEvent.submit(container.querySelector('form')!) }
}

describe('PanelAlertForm', () => {
  afterEach(cleanup)

  it('edita una alerta ya empezada y reenvía sus fechas sin recortarlas al minuto', async () => {
    const { onSubmit, submit } = setup()

    submit()

    await waitFor(() => expect(onSubmit).toHaveBeenCalledOnce())
    expect(onSubmit.mock.calls[0][0]).toMatchObject({
      visible_from: started.visible_from,
      visible_until: started.visible_until,
    })
  })

  it('no deja mover el inicio a otra fecha pasada', async () => {
    const { onSubmit, from, submit } = setup()

    fireEvent.change(from, { target: { value: toDatetimeLocalValue('2021-01-01T09:00:00Z') } })
    submit()

    expect(await screen.findByText('panelAlerts.validation.visibleFromPast')).toBeTruthy()
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('al vaciar la etiqueta del botón la envía vacía para que se borre', async () => {
    const { onSubmit, submit } = setup()

    fireEvent.change(screen.getByDisplayValue('Ver'), { target: { value: '' } })
    submit()

    await waitFor(() => expect(onSubmit).toHaveBeenCalledOnce())
    expect(onSubmit.mock.calls[0][0].translations).toEqual({ text: { es: 'Hola' }, action_label: {} })
  })

  it('pide duración o fin si la alerta se repite', async () => {
    const { onSubmit, until, submit } = setup()

    fireEvent.click(screen.getByText('cron'))
    fireEvent.change(until, { target: { value: '' } })
    submit()

    expect(await screen.findByText('panelAlerts.validation.durationRequired')).toBeTruthy()
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('muestra el motivo que da la API al rechazar el guardado', async () => {
    const { onSubmit, submit } = setup()
    onSubmit.mockRejectedValue(new Error('La expresión cron no es válida.'))

    submit()

    expect(await screen.findByText('La expresión cron no es válida.')).toBeTruthy()
  })
})
