import { useCallback } from 'react'
import { useUserProfile } from '../../user-profile'
import type { MeProfile } from '../../../types/users'

export interface EmployeeData {
  personal_email: string | null
  position_type: string | null
  supervisor_name: string | null
  mentor_name: string | null
  keys: string | null
  date_keys_handover: string | null
  date_keys_return: string | null
  iban: string | null
  id_card_rfid: string | null
  car_registration_number_1: string | null
  car_registration_number_2: string | null
  car_registration_number_3: string | null
}

type MeProfileWithEmployee = MeProfile & {
  employee?: EmployeeData | null
  /** `unavailable`: Odoo no responde y `employee` llega vacío, no es que no haya datos. */
  employee_status?: 'ok' | 'unavailable'
}

/**
 * Datos del empleado que devuelve `GET /me` bajo la clave `employee`
 * (los inyecta `DashboardProfileResolver`).
 *
 * Salen del perfil (`useUserProfile`), no de `useAuth()`: el usuario de la
 * sesión solo lleva los claims básicos del token y nunca trae `employee`.
 */
export function useMyEmployeeData(): {
  data: EmployeeData | null
  unavailable: boolean
  /** Refleja en el perfil ya cargado los campos recién guardados. */
  applyChanges: (changes: Partial<EmployeeData>) => void
} {
  const { profile, setProfile } = useUserProfile()
  const current = profile as MeProfileWithEmployee | null

  const applyChanges = useCallback(
    (changes: Partial<EmployeeData>) => {
      if (!current) return
      const next = { ...current, employee: { ...current.employee, ...changes } }
      setProfile(next as MeProfile)
    },
    [current, setProfile],
  )

  return {
    data: current?.employee ?? null,
    unavailable: current?.employee_status === 'unavailable',
    applyChanges,
  }
}
