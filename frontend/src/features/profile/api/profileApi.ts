import { apiFetchJson } from '../../../api/http'
import type { EmployeeFormInput } from '../lib/profileSchema'
import type { EmployeeData } from './employeeApi'

// ODOO_BRIDGE — Este módulo llama a un controlador puente temporal.
// Reemplazar la URL y el tipo de retorno cuando Odoo proporcione el API de escritura.
// Ver: MeEmployeeController, UpdateMeEmployeeRequest, migración employee_profile_overrides.
//
// Solo se envían los campos cambiados: el backend deja como están los que no llegan.
export async function updateProfile(updates: Partial<EmployeeFormInput>): Promise<Partial<EmployeeData>> {
  const res = await apiFetchJson<{ data: Partial<EmployeeData> }>('/me/employee', {
    method: 'PATCH',
    body: updates,
  })
  return res.data
}
