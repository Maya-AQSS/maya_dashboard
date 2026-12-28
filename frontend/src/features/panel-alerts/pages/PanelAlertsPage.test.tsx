import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { ToastProvider } from '@ceedcv-maya/shared-ui-react'

const granted = vi.hoisted(() => new Set<string>())

vi.mock('@ceedcv-maya/shared-i18n-react', () => ({
  useLocale: () => ({ t: (k: string) => k, dateLocale: 'es-ES' }),
}))
vi.mock('../../user-profile', () => ({
  useUserProfile: () => ({ hasPermission: (slug: string) => granted.has(slug) }),
}))
vi.mock('../hooks/usePanelAlerts', () => ({
  usePanelAlerts: () => ({ alerts: [], meta: null, loading: false, error: null, onDelete: vi.fn() }),
}))
vi.mock('../components/SystemNotificationsTab', () => ({ SystemNotificationsTab: () => null }))
vi.mock('../api/notificationRulesApi', () => ({
  listNotificationRules: vi.fn().mockResolvedValue({
    data: [{ id: 1, name: 'Regla', evaluator_key: 'dms.generic_condition', source_app: 'maya-dms', schedule_cron: '0 7 * * *', params: {}, enabled: true }],
    meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
  }),
  updateNotificationRule: vi.fn(),
  deleteNotificationRule: vi.fn(),
}))

import PanelAlertsPage from './PanelAlertsPage'

function renderPage(permissions: string[], url = '/panel-alerts') {
  granted.clear()
  permissions.forEach((p) => granted.add(`dashboard.${p}`))
  return render(
    <MemoryRouter initialEntries={[url]}>
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <ToastProvider>
          <PanelAlertsPage />
        </ToastProvider>
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

describe('PanelAlertsPage: permisos de las reglas', () => {
  afterEach(cleanup)

  it('sin el permiso de reglas no enseña su pestaña, aunque se pida en la dirección', () => {
    renderPage(['panel_alerts.index', 'panel_alerts.create', 'panel_alerts.update'], '/panel-alerts?tab=rules')

    expect(screen.getByText('panelAlerts.tabAlerts')).toBeTruthy()
    expect(screen.queryByText('panelAlerts.tabRules')).toBeNull()
    expect(screen.queryByText('Regla')).toBeNull()
  })

  it('con solo el de verlas, las lista sin ofrecer cambios', async () => {
    renderPage(['panel_alert_rules.index'])

    expect(await screen.findByText('Regla')).toBeTruthy()
    expect(screen.queryByText('panelAlerts.tabAlerts')).toBeNull()
    expect(screen.queryByRole('button', { name: /actions\.(create|edit|delete|test)/ })).toBeNull()
  })

  it('cada acción pide su permiso', async () => {
    renderPage(['panel_alerts.index', 'panel_alert_rules.index', 'panel_alert_rules.create', 'panel_alert_rules.delete'])
    fireEvent.click(screen.getByText('panelAlerts.tabRules'))

    expect(await screen.findByRole('button', { name: 'actions.delete' })).toBeTruthy()
    expect(screen.getByRole('button', { name: '+ actions.create' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'actions.edit' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'actions.test' })).toBeNull()
  })

  it('sin ninguno de los dos permisos, no enseña nada', () => {
    renderPage(['panel_alerts.update'])

    expect(screen.getByRole('status').textContent).toBe('panelAlerts.noPermission')
  })
})
