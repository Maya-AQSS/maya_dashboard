import { EditorContentHtml } from '@ceedcv-maya/shared-editor-react'
import { Button } from '@ceedcv-maya/shared-ui-react'
import { useTranslation } from 'react-i18next'
import { useUserAlerts } from '../../alerts/hooks/useUserAlerts'
import type { AlertItem } from '../../alerts/types/alertItem'

const COLOR_CLASSES = {
  amber: 'bg-warning-light dark:bg-warning-dark/20 border-warning/20 dark:border-warning/50 text-warning-dark dark:text-warning',
  blue: 'bg-info-light dark:bg-info-dark/20 border-info/20 dark:border-info/50 text-info-dark dark:text-info',
  red: 'bg-danger-light dark:bg-danger-dark/20 border-danger/20 dark:border-danger/50 text-danger-dark dark:text-danger',
  green: 'bg-success-light dark:bg-success-dark/20 border-success/20 dark:border-success/50 text-success-dark dark:text-success',
}

const BUTTON_CLASSES = {
  amber: 'bg-warning-light hover:bg-warning/20 dark:bg-warning-dark/40 dark:hover:bg-warning-dark/60 text-warning-dark dark:text-warning',
  blue: 'bg-info-light hover:bg-info/20 dark:bg-info-dark/40 dark:hover:bg-info-dark/60 text-info-dark dark:text-info',
  red: 'bg-danger-light hover:bg-danger/20 dark:bg-danger-dark/40 dark:hover:bg-danger-dark/60 text-danger-dark dark:text-danger',
  green: 'bg-success-light hover:bg-success/20 dark:bg-success-dark/40 dark:hover:bg-success-dark/60 text-success-dark dark:text-success',
}

/**
 * Widget de avisos: lista de alertas con su color de severidad. La tarjeta y el
 * título los pone el `WidgetFrame`.
 */
function UserAlertsWidget() {
  const { t } = useTranslation('common')
  const { alerts, loading, dismiss, clockIn } = useUserAlerts()

  const handleAction = (alert: AlertItem) => {
    if (alert.actionKind === 'clockIn') {
      clockIn()
      return
    }
    if (alert.actionUrl) {
      window.location.assign(alert.actionUrl)
    }
  }

  return (
    <>
      {loading && (
        <div className="flex flex-col gap-2">
          {[1, 2].map((n) => (
            <div key={n} className="h-10 bg-ui-border-l dark:bg-ui-dark-border rounded-lg animate-pulse" />
          ))}
        </div>
      )}

      {!loading && alerts.length === 0 && (
        <div className="flex flex-col items-center justify-center py-5 gap-1">
          <p className="text-base font-semibold text-text-primary dark:text-text-dark-primary">
            {t('dashboard.userAlerts.emptyTitle', { defaultValue: 'Sin avisos' })}
          </p>
          <p className="text-sm text-text-secondary dark:text-text-dark-secondary text-center">
            {t('dashboard.userAlerts.empty')}
          </p>
        </div>
      )}

      {!loading && alerts.length > 0 && (
        <div className="flex flex-col gap-2">
          {alerts.map((alert) => {
            const colorCls = COLOR_CLASSES[alert.color] ?? COLOR_CLASSES.blue
            const btnCls = BUTTON_CLASSES[alert.color] ?? BUTTON_CLASSES.blue
            return (
              <div
                key={alert.id}
                className={`flex items-center gap-2 px-3 py-2 rounded-lg border text-sm ${colorCls}`}
              >
                <EditorContentHtml
                  html={alert.text}
                  className="flex-1 min-w-0 text-sm [&_p]:m-0"
                />
                {alert.actionLabel && (
                  <Button
                    variant="unstyled"
                    size="xs"
                    onClick={() => handleAction(alert)}
                    className={`shrink-0 px-2 py-0.5 rounded text-xs font-medium transition ${btnCls}`}
                  >
                    {alert.actionLabel}
                  </Button>
                )}
                {alert.canDismiss !== false && (
                  <Button
                    variant="unstyled"
                    size="xs"
                    onClick={() => dismiss(alert.id)}
                    aria-label={t('dashboard.userAlerts.dismissAria')}
                    title={t('dashboard.userAlerts.dismissTitle')}
                    className={`shrink-0 w-6 h-6 rounded-md flex items-center justify-center text-sm transition ${btnCls}`}
                  >
                    ×
                  </Button>
                )}
              </div>
            )
          })}
        </div>
      )}
    </>
  )
}

export default UserAlertsWidget
