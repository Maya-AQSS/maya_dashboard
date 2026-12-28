import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

vi.mock('@ceedcv-maya/shared-i18n-react', () => ({
  useLocale: () => ({ t: (k: string) => k, dateLocale: 'es-ES' }),
}))

vi.mock('../api/notificationDefinitionsApi', () => ({
  listNotificationDefinitions: vi.fn(),
  setNotificationDefinitionEnabled: vi.fn(),
}))

vi.mock('../api/notificationSampleApi', () => ({ fireNotificationSample: vi.fn() }))

import { listNotificationDefinitions } from '../api/notificationDefinitionsApi'
import { fireNotificationSample } from '../api/notificationSampleApi'
import { MemoryRouter } from 'react-router-dom'
import { ToastProvider } from '@ceedcv-maya/shared-ui-react'
import { SystemNotificationsTab } from './SystemNotificationsTab'

const definition = {
  id: 1,
  key: 'document.published',
  source_app: 'maya-dms',
  category: 'event',
  label: 'Documento publicado',
  enabled: true,
  default_severity: 'info',
  last_evaluated_at: null,
}

function renderTab(canToggle: boolean) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <MemoryRouter>
      <QueryClientProvider client={client}>
        <ToastProvider>
          <SystemNotificationsTab canToggle={canToggle} />
        </ToastProvider>
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

describe('SystemNotificationsTab', () => {
  beforeEach(() => {
    vi.mocked(listNotificationDefinitions).mockResolvedValue({
      data: [definition],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
    } as never)
    vi.mocked(fireNotificationSample).mockResolvedValue(true)
  })

  afterEach(() => {
    cleanup()
    vi.clearAllMocks()
  })

  it('no ofrece «Probar» a quien no puede cambiar el catálogo', async () => {
    renderTab(false)

    expect(await screen.findByText('Documento publicado')).toBeTruthy()
    expect(screen.queryByText('actions.test')).toBeNull()
  })

  it('«Probar» pide la muestra de ese tipo', async () => {
    renderTab(true)

    fireEvent.click(await screen.findByText('actions.test'))

    await waitFor(() => expect(fireNotificationSample).toHaveBeenCalledWith('document.published'))
  })
})
