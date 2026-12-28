import { beforeEach, describe, expect, it, vi } from 'vitest'

const apiFetchJsonMock = vi.hoisted(() => vi.fn())

vi.mock('../../../api/http', async () => {
  const { ApiHttpError, mapApiError } = await import('@ceedcv-maya/shared-auth-react')
  return { ApiHttpError, mapApiError, apiFetchJson: apiFetchJsonMock }
})

import { ApiHttpError } from '@ceedcv-maya/shared-auth-react'
import { postClockIn, postClockOut } from './clockInApi'

describe('clockInApi', () => {
  beforeEach(() => {
    apiFetchJsonMock.mockReset()
  })

  it('ficha sin elegir terminal', async () => {
    apiFetchJsonMock.mockResolvedValueOnce({ id: '1' })
    await postClockIn('u 1')
    expect(apiFetchJsonMock).toHaveBeenCalledWith('/dashboard/user/u%201/attendances', { method: 'POST', body: {} })
  })

  it.each([409, 422, 503])('con un %i enseña el motivo que da el backend', async (status) => {
    apiFetchJsonMock.mockRejectedValue(new ApiHttpError('Ya tienes una entrada abierta hoy.', status))
    await expect(postClockIn('u-1')).rejects.toThrow('Ya tienes una entrada abierta hoy.')
    await expect(postClockOut('u-1')).rejects.toThrow('Ya tienes una entrada abierta hoy.')
  })

  it('los demás errores siguen siendo una clave de traducción', async () => {
    apiFetchJsonMock.mockRejectedValueOnce(new ApiHttpError('Server Error', 500))
    await expect(postClockIn('u-1')).rejects.toThrow('dashboard.fichaje.errorServer')
  })
})
