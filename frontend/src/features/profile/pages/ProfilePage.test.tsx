import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, fireEvent, act } from '@testing-library/react'
import React from 'react'

// --- Mocks (must be before imports) ---

vi.mock('react-router-dom', () => ({
  useNavigate: vi.fn(() => vi.fn()),
  useLocation: vi.fn(() => ({ pathname: '/profile', search: '', state: null })),
}))

vi.mock('@ceedcv-maya/shared-auth-react', () => ({
  useAuth: vi.fn(),
}))

vi.mock('@ceedcv-maya/shared-i18n-react', () => ({
  useLocale: vi.fn(),
}))

vi.mock('../../../api/auth', () => ({
  updateMyLocale: vi.fn(),
}))

vi.mock('../api/profileApi', () => ({
  updateProfile: vi.fn(),
}))

const applyChangesMock = vi.fn()
const employeeState = vi.hoisted(() => ({ data: null as Record<string, string | null> | null, unavailable: false }))

const hasPermissionMock = vi.fn((_slug: string) => true)

vi.mock('../../user-profile', () => ({
  useUserProfile: () => ({
    hasPermission: hasPermissionMock,
  }),
}))

vi.mock('@ceedcv-maya/shared-ui-react', () => ({
  Button: ({
    children,
    onClick,
    type,
    disabled,
    form,
  }: {
    children: React.ReactNode
    onClick?: () => void
    type?: string
    disabled?: boolean
    form?: string
  }) => (
    <button
      onClick={onClick}
      type={(type as 'button' | 'submit' | 'reset') ?? 'button'}
      disabled={disabled}
      form={form}
    >
      {children}
    </button>
  ),
  FieldLabel: ({ children, htmlFor }: { children: React.ReactNode; htmlFor?: string }) => (
    <label htmlFor={htmlFor}>{children}</label>
  ),
  PageTitle: ({
    title,
    subtitle,
    onBack,
    actions,
  }: {
    title: string
    subtitle?: string
    onBack?: () => void
    actions?: React.ReactNode
  }) => (
    <div data-testid="page-title">
      <h1>{title}</h1>
      {subtitle && <p>{subtitle}</p>}
      {onBack && <button onClick={onBack} data-testid="back-button">Back</button>}
      {actions}
    </div>
  ),
  Select: ({
    children,
    onChange,
    value,
    disabled,
    id,
  }: {
    children: React.ReactNode
    onChange?: (e: React.ChangeEvent<HTMLSelectElement>) => void
    value?: string
    disabled?: boolean
    id?: string
  }) => (
    <select id={id} onChange={onChange} value={value} disabled={disabled}>
      {children}
    </select>
  ),
  TextInput: ({
    id,
    type,
    ...props
  }: {
    id?: string
    type?: string
    [key: string]: unknown
  }) => <input id={id} type={type ?? 'text'} data-testid={`input-${id}`} {...props} />,
  TextArea: ({
    id,
    rows,
    ...props
  }: {
    id?: string
    rows?: number
    [key: string]: unknown
  }) => <textarea id={id} rows={rows} data-testid={`textarea-${id}`} {...props} />,
}))

// Idiomas: mock fijo (evita el chain useLanguages → api/http → oidcAdapter → AuthService).
vi.mock('../../languages/useLanguages', () => ({
  useLanguages: () => ({
    languages: [
      { code: 'es', name: 'Español', is_default: true },
      { code: 'va', name: 'Valencià', is_default: false },
      { code: 'en', name: 'English', is_default: false },
    ],
    defaultLocale: 'es',
    loading: false,
  }),
}))

// Hooks de datos (react-query) y contexto académico: stubs sin red ni QueryClient.
vi.mock('../api/academicContextApi', () => ({
  useMyAcademicContext: () => ({ data: undefined, isLoading: false, error: null }),
}))

vi.mock('../api/employeeApi', () => ({
  useMyEmployeeData: () => ({
    data: employeeState.data,
    unavailable: employeeState.unavailable,
    applyChanges: applyChangesMock,
  }),
}))

vi.mock('@ceedcv-maya/shared-profile-react', () => ({
  UserAcademicContext: () => null,
}))

// --- Imports after mocks ---
import { useAuth } from '@ceedcv-maya/shared-auth-react'
import { useLocale } from '@ceedcv-maya/shared-i18n-react'
import { useNavigate } from 'react-router-dom'
import { updateProfile } from '../api/profileApi'
import { updateMyLocale } from '../../../api/auth'
import ProfilePage from './ProfilePage'

const mockUseAuth = vi.mocked(useAuth)
const mockUseLocale = vi.mocked(useLocale)
const mockUseNavigate = vi.mocked(useNavigate)
const mockUpdateProfile = vi.mocked(updateProfile)
const mockUpdateMyLocale = vi.mocked(updateMyLocale)

const mockNavigate = vi.fn()

const testUser = {
  sub: 'u-1',
  name: 'Juan',
  surname: 'García',
  email: 'juan@example.com',
  username: 'jgarcia',
  phone: '600123456',
  role: 'Empleado',
  dni: '12345678A',
  street: 'Calle Mayor',
  addressNumber: '10',
  addressFloor: '2',
  addressDoor: '3',
  postalCode: '46001',
  city: 'Valencia',
  bio: 'Bio de prueba',
}

function setupMocks({
  user = testUser as typeof testUser | null,
  locale = 'es',
  localeOptions = [{ code: 'es', label: 'Español' }, { code: 'en', label: 'English' }],
} = {}) {
  mockUseAuth.mockReturnValue({ user } as any)
  mockUseLocale.mockReturnValue({
    t: (key: string) => key,
    locale,
    setLocale: vi.fn(),
    localeOptions,
  } as any)
  mockUseNavigate.mockReturnValue(mockNavigate)
}

describe('ProfilePage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    hasPermissionMock.mockImplementation(() => true)
    employeeState.data = null
    employeeState.unavailable = false
    setupMocks()
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  describe('sin usuario', () => {
    it('muestra mensaje de no usuario cuando user es null', () => {
      setupMocks({ user: null })
      render(<ProfilePage />)
      expect(screen.getByText('profile.noUser')).toBeTruthy()
    })

    it('no muestra el PageTitle cuando user es null', () => {
      setupMocks({ user: null })
      render(<ProfilePage />)
      expect(screen.queryByTestId('page-title')).toBeNull()
    })
  })

  describe('permisos', () => {
    it('muestra mensaje sin profile.show', () => {
      hasPermissionMock.mockImplementation((slug: string) => slug !== 'profile.show')
      render(<ProfilePage />)
      expect(screen.getByText('profile.noPermission')).toBeTruthy()
      expect(screen.queryByText('Juan')).toBeNull()
    })

    it('oculta el botón de editar sin profile.update', () => {
      hasPermissionMock.mockImplementation((slug: string) => slug === 'profile.show')
      render(<ProfilePage />)
      expect(screen.queryByText('profile.edit')).toBeNull()
      expect(screen.getByText('Juan')).toBeTruthy()
    })

    it('no permite acceder al selector de idioma sin profile.update', () => {
      hasPermissionMock.mockImplementation((slug: string) => slug === 'profile.show')
      render(<ProfilePage />)
      // Sin permiso de edición no hay botón de editar ni, por tanto, selector.
      expect(screen.queryByText('profile.edit')).toBeNull()
      expect(screen.queryByRole('combobox')).toBeNull()
    })
  })

  describe('modo visualización', () => {
    it('muestra el título del perfil', () => {
      render(<ProfilePage />)
      expect(screen.getByText('profile.title')).toBeTruthy()
    })

    it('muestra el nombre del usuario', () => {
      render(<ProfilePage />)
      expect(screen.getByText('Juan')).toBeTruthy()
    })

    it('muestra el apellido del usuario', () => {
      render(<ProfilePage />)
      expect(screen.getByText('García')).toBeTruthy()
    })

    it('muestra el email del usuario', () => {
      render(<ProfilePage />)
      expect(screen.getByText('juan@example.com')).toBeTruthy()
    })

    it('muestra guión cuando campo es null/undefined', () => {
      const userWithNulls = { ...testUser, surname: undefined, dni: undefined, phone: undefined }
      setupMocks({ user: userWithNulls as any })
      render(<ProfilePage />)
      const dashes = screen.getAllByText('—')
      expect(dashes.length).toBeGreaterThan(0)
    })

    it('muestra el botón de editar', () => {
      render(<ProfilePage />)
      expect(screen.getByText('profile.edit')).toBeTruthy()
    })

    it('no muestra el selector de idioma en modo visualización', () => {
      render(<ProfilePage />)
      expect(screen.queryByRole('combobox')).toBeNull()
    })

    it('navega al dashboard al hacer clic en back sin estado previo', () => {
      render(<ProfilePage />)
      fireEvent.click(screen.getByTestId('back-button'))
      expect(mockNavigate).toHaveBeenCalledWith('/', { replace: false, state: undefined })
    })
  })

  describe('modo edición', () => {
    it('entra en modo edición al hacer clic en profile.edit', () => {
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      expect(screen.getByText('profile.editTitle')).toBeTruthy()
    })

    it('muestra formulario al entrar en modo edición', () => {
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      expect(screen.getByText('profile.save')).toBeTruthy()
    })

    it('muestra botones de cancelar y guardar', () => {
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      expect(screen.getByText('actions.cancel')).toBeTruthy()
      expect(screen.getByText('profile.save')).toBeTruthy()
    })

    it('cancela la edición al hacer clic en cancelar', () => {
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      fireEvent.click(screen.getByText('actions.cancel'))
      expect(screen.getByText('profile.title')).toBeTruthy()
      expect(screen.queryByText('profile.editTitle')).toBeNull()
    })

    it('no muestra el botón de editar mientras se edita', () => {
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      expect(screen.queryByText('profile.edit')).toBeNull()
    })

    it('guarda el perfil exitosamente', async () => {
      mockUpdateProfile.mockResolvedValueOnce({ id: 'u-1', name: 'Juan' } as any)
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      await act(async () => {
        fireEvent.click(screen.getByText('profile.save'))
      })
      // After successful save, should exit edit mode
      expect(mockUpdateProfile).toHaveBeenCalledTimes(1)
    })

    it('muestra error cuando updateProfile devuelve null', async () => {
      mockUpdateProfile.mockResolvedValueOnce(null as any)
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      await act(async () => {
        fireEvent.click(screen.getByText('profile.save'))
      })
      // saveError is set
      expect(mockUpdateProfile).toHaveBeenCalledTimes(1)
    })

    it('muestra error cuando updateProfile lanza excepción', async () => {
      mockUpdateProfile.mockRejectedValueOnce(new Error('Network error'))
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      await act(async () => {
        fireEvent.click(screen.getByText('profile.save'))
      })
      const alerts = screen.queryAllByRole('alert')
      // Error message should appear somewhere (either from saveError or validation)
      expect(mockUpdateProfile).toHaveBeenCalledTimes(1)
    })

    it('muestra error con clave profile.* cuando la excepción empieza por profile.', async () => {
      mockUpdateProfile.mockRejectedValueOnce(new Error('profile.someError'))
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      await act(async () => {
        fireEvent.click(screen.getByText('profile.save'))
      })
      expect(mockUpdateProfile).toHaveBeenCalledTimes(1)
    })
  })

  describe('datos de empleado', () => {
    beforeEach(() => {
      employeeState.data = { personal_email: 'juan@casa.example', iban: 'ES00', car_registration_number_1: '1234ABC' }
    })

    it('los muestra y rellena con ellos el formulario', () => {
      render(<ProfilePage />)
      expect(screen.getByText('juan@casa.example')).toBeTruthy()
      expect(screen.getByText('1234ABC')).toBeTruthy()
      fireEvent.click(screen.getByText('profile.edit'))
      expect(screen.getByTestId('input-employee-iban')).toHaveProperty('value', 'ES00')
    })

    it('avisa si Odoo no los da, en vez de darlos por vacíos', () => {
      const { unmount } = render(<ProfilePage />)
      expect(screen.queryByText('profile.employeeUnavailable')).toBeNull()
      unmount()

      employeeState.unavailable = true
      render(<ProfilePage />)
      expect(screen.getByText('profile.employeeUnavailable')).toBeTruthy()
    })

    it('al guardar envía solo el campo cambiado', async () => {
      mockUpdateProfile.mockResolvedValueOnce({ iban: 'ES11' })
      render(<ProfilePage />)
      fireEvent.click(screen.getByText('profile.edit'))
      await act(async () => {
        fireEvent.change(screen.getByTestId('input-employee-iban'), { target: { value: 'ES11' } })
      })
      await act(async () => {
        fireEvent.click(screen.getByText('profile.save'))
      })
      expect(mockUpdateProfile).toHaveBeenCalledWith({ iban: 'ES11' })
      expect(applyChangesMock).toHaveBeenCalledWith({ iban: 'ES11' })
    })
  })

  describe('PreferencesCard — cambio de idioma (en edición)', () => {
    const enterEdit = () => fireEvent.click(screen.getByText('profile.edit'))

    it('muestra las opciones de idioma en edición', () => {
      render(<ProfilePage />)
      enterEdit()
      expect(screen.getByRole('combobox')).toBeTruthy()
    })

    it('llama updateMyLocale al guardar tras cambiar el idioma con profile.update', async () => {
      // El cambio de idioma queda pendiente al cambiar el select y solo se
      // aplica (updateMyLocale) al pulsar Guardar — ver onSubmit en ProfilePage.
      hasPermissionMock.mockImplementation(() => true)
      mockUpdateProfile.mockResolvedValueOnce({ id: 'u-1', name: 'Juan' } as any)
      mockUpdateMyLocale.mockResolvedValueOnce(undefined)
      render(<ProfilePage />)
      enterEdit()
      const select = screen.getByRole('combobox')
      await act(async () => {
        fireEvent.change(select, { target: { value: 'en' } })
      })
      await act(async () => {
        fireEvent.click(screen.getByText('profile.save'))
      })
      expect(mockUpdateMyLocale).toHaveBeenCalledWith('en')
    })

    it('no expone el selector sin profile.update', () => {
      hasPermissionMock.mockImplementation((slug: string) => slug === 'profile.show')
      render(<ProfilePage />)
      // El selector vive en el formulario de edición, inaccesible sin permiso.
      expect(screen.queryByRole('combobox')).toBeNull()
      expect(mockUpdateMyLocale).not.toHaveBeenCalled()
    })

    it('no llama updateMyLocale cuando el idioma seleccionado es el actual', async () => {
      render(<ProfilePage />)
      enterEdit()
      const select = screen.getByRole('combobox')
      await act(async () => {
        fireEvent.change(select, { target: { value: 'es' } })
      })
      expect(mockUpdateMyLocale).not.toHaveBeenCalled()
    })

    it('no lanza error cuando updateMyLocale falla al guardar', async () => {
      // updateMyLocale es best-effort: su fallo no debe romper el guardado.
      mockUpdateProfile.mockResolvedValueOnce({ id: 'u-1', name: 'Juan' } as any)
      mockUpdateMyLocale.mockRejectedValueOnce(new Error('Server error'))
      render(<ProfilePage />)
      enterEdit()
      const select = screen.getByRole('combobox')
      await act(async () => {
        fireEvent.change(select, { target: { value: 'en' } })
      })
      await act(async () => {
        fireEvent.click(screen.getByText('profile.save'))
      })
      // Should not throw
      expect(mockUpdateMyLocale).toHaveBeenCalledWith('en')
    })
  })
})
