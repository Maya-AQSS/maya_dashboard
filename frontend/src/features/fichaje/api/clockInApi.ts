import { ApiHttpError, apiFetchJson, mapApiError } from '../../../api/http'

interface ClockInResponse {
  id: string
  user_id: string
  check_in: string
  check_out: string | null
  source: string | null
}

/**
 * El backend explica, ya traducido, por qué no se ha fichado: si hay una entrada abierta, si Odoo no
 * responde o si puede que sí esté registrado. Ese texto dice más que uno genérico por estado HTTP.
 */
function clockError(err: unknown): Error {
  if (err instanceof ApiHttpError && [409, 422, 503].includes(err.status) && err.message) {
    return new Error(err.message)
  }
  return mapApiError(err, 'dashboard.fichaje')
}

/**
 * Registra la entrada del usuario con la hora de ahora: el backend la registra en Odoo con el
 * endpoint de maya_attendance (D21), que pone la hora, y con el terminal del dashboard.
 */
export async function postClockIn(userId: string): Promise<ClockInResponse> {
  if (!userId) throw new Error('dashboard.fichaje.errorLoad')

  try {
    return await apiFetchJson<ClockInResponse>(
      `/dashboard/user/${encodeURIComponent(userId)}/attendances`,
      { method: 'POST', body: {} },
    )
  } catch (err) {
    throw clockError(err)
  }
}

/**
 * Registra la salida del usuario (cierra su entrada abierta de hoy) con la hora de ahora.
 * Devuelve el tramo cerrado. Lanza si hoy no hay ninguna entrada abierta.
 */
export async function postClockOut(userId: string): Promise<ClockInResponse> {
  if (!userId) throw new Error('dashboard.fichaje.errorLoad')

  try {
    return await apiFetchJson<ClockInResponse>(
      `/dashboard/user/${encodeURIComponent(userId)}/attendances/check-out`,
      { method: 'POST' },
    )
  } catch (err) {
    throw clockError(err)
  }
}
