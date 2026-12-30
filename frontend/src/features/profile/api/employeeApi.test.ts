import { describe, it, expect, vi, beforeEach } from 'vitest'
import { renderHook } from '@testing-library/react'

const state = vi.hoisted(() => ({ profile: null as Record<string, unknown> | null, setProfile: vi.fn() }))

vi.mock('../../user-profile', () => ({ useUserProfile: () => state }))

import { useMyEmployeeData } from './employeeApi'

describe('useMyEmployeeData', () => {
  beforeEach(() => {
    state.profile = null
    state.setProfile.mockReset()
  })

  it('lee `employee` del perfil de /me', () => {
    state.profile = { id: 'u-1', employee: { iban: 'ES00' } }
    expect(renderHook(() => useMyEmployeeData()).result.current.data).toEqual({ iban: 'ES00' })
  })

  it('devuelve null mientras no hay perfil', () => {
    const { result } = renderHook(() => useMyEmployeeData())
    expect(result.current.data).toBeNull()
    result.current.applyChanges({ iban: 'ES11' })
    expect(state.setProfile).not.toHaveBeenCalled()
  })

  it('distingue «sin datos» de «no disponibles»', () => {
    state.profile = { id: 'u-1', employee: {}, employee_status: 'ok' }
    expect(renderHook(() => useMyEmployeeData()).result.current.unavailable).toBe(false)
    state.profile = { id: 'u-1', employee: {}, employee_status: 'unavailable' }
    expect(renderHook(() => useMyEmployeeData()).result.current.unavailable).toBe(true)
  })

  it('applyChanges conserva el resto del perfil y de los datos', () => {
    state.profile = { id: 'u-1', permissions: ['profile.show'], employee: { iban: 'ES00', keys: 'HO' } }
    renderHook(() => useMyEmployeeData()).result.current.applyChanges({ iban: 'ES11' })
    expect(state.setProfile).toHaveBeenCalledWith({
      id: 'u-1',
      permissions: ['profile.show'],
      employee: { iban: 'ES11', keys: 'HO' },
    })
  })
})
