<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\DTOs\AttendanceDto;
use App\Services\Contracts\AttendanceWriterInterface;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registra los fichajes en Odoo con `POST /api/v1/attendance/clock` de maya_attendance (D21).
 *
 * - Autenticación: `Authorization: Bearer <ODOO_ATTENDANCE_API_KEY>`, la clave de API del usuario
 *   técnico de fichajes de Odoo (solo puede crear fichajes; la clave está en Vault).
 * - El empleado se identifica por el `sub` del token de Keycloak, que en Odoo es `res_users.oauth_uid`
 *   (D26, R4). La hora la pone Odoo.
 * - Sin reintentos: Odoo no duplica (409 si ya hay una entrada abierta o no hay ninguna que cerrar).
 */
final class OdooAttendanceClient implements AttendanceWriterInterface
{
    private const PATH = '/api/v1/attendance/clock';

    public function __construct(
        private readonly ?string $baseUrl,
        #[\SensitiveParameter]
        private readonly ?string $apiKey,
        private readonly float $timeout = 5.0,
    ) {}

    public function clockIn(string $userId, string $terminalId): AttendanceDto
    {
        $context = ['user_id' => $userId, 'type' => 'I'];
        $attendance = $this->section($this->post($userId, 'I', $terminalId), 'attendance', $context);

        return AttendanceDto::fromRow([
            'id' => $attendance['id'],
            'user_id' => $userId,
            'check_in' => $attendance['check_time'],
            'check_out' => null,
            'source' => $attendance['terminal_id'] ?? $terminalId,
        ]);
    }

    public function clockOut(string $userId, string $terminalId): AttendanceDto
    {
        $context = ['user_id' => $userId, 'type' => 'O'];
        $body = $this->post($userId, 'O', $terminalId);
        $attendance = $this->section($body, 'attendance', $context);
        $checkIn = $this->section($body, 'check_in', $context);

        // El tramo es el de la entrada que se cierra (mismo id que en la lectura por FDW).
        return AttendanceDto::fromRow([
            'id' => $checkIn['id'],
            'user_id' => $userId,
            'check_in' => $checkIn['check_time'],
            'check_out' => $attendance['check_time'],
            'source' => $checkIn['terminal_id'] ?? null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function post(string $userId, string $type, string $terminalId): array
    {
        $context = ['user_id' => $userId, 'type' => $type];

        if (blank($this->baseUrl) || blank($this->apiKey)) {
            Log::warning('Fichajes: falta ODOO_URL u ODOO_ATTENDANCE_API_KEY', $context);

            throw AttendanceWriteException::unavailable('faltan ODOO_URL u ODOO_ATTENDANCE_API_KEY');
        }

        try {
            $response = Http::baseUrl(rtrim((string) $this->baseUrl, '/'))
                ->withToken((string) $this->apiKey)
                ->acceptJson()
                ->asJson()
                ->connectTimeout($this->timeout)
                ->timeout($this->timeout)
                ->post(self::PATH, [
                    'oauth_uid' => $userId,
                    'type' => $type,
                    'terminal_id' => $terminalId,
                ]);
        } catch (ConnectionException $e) {
            // Guzzle solo da ConnectException, también si se agota el tiempo, cuando no llegó a conectar.
            if ($e->getPrevious() instanceof ConnectException) {
                Log::warning('Fichajes: no se ha podido conectar con Odoo', [...$context, 'error' => $e->getMessage()]);

                throw AttendanceWriteException::unavailable('sin conexión', $e);
            }

            throw $this->unconfirmed('sin respuesta', $context, $e);
        } catch (RequestException $e) {
            throw $this->mayBeRecorded($e->response)
                ? $this->unconfirmed("respuesta {$e->response->status()} cortada", $context, $e)
                : $this->rejected($e->response, 'respuesta cortada', $context);
        }

        if ($response->status() === 201 && is_array($response->json())) {
            return $response->json();
        }

        if ($this->mayBeRecorded($response)) {
            throw $this->unconfirmed("respuesta {$response->status()} que no se entiende", $context);
        }

        $code = $response->json('code');

        throw match (true) {
            $response->status() === 409 && $code === 'ALREADY_CHECKED_IN' => AttendanceWriteException::alreadyCheckedIn(),
            $response->status() === 409 && $code === 'NO_OPEN_CHECK_IN' => AttendanceWriteException::noOpenCheckIn(),
            $response->status() === 404 && $code === 'EMPLOYEE_NOT_FOUND' => AttendanceWriteException::employeeNotFound(),
            default => $this->rejected($response, 'respuesta inesperada', $context),
        };
    }

    /**
     * Solo un rechazo (4xx) dice que Odoo no lo ha registrado. Un 5xx puede venir del proxy, con el
     * fichaje ya guardado.
     */
    private function mayBeRecorded(Response $response): bool
    {
        return $response->successful() || $response->serverError();
    }

    /**
     * @param  array{user_id: string, type: string}  $context
     */
    private function unconfirmed(string $detail, array $context, ?Throwable $previous = null): AttendanceWriteException
    {
        Log::error('Fichajes: no se sabe si Odoo lo ha registrado', [...$context, 'detail' => $detail, 'error' => $previous?->getMessage()]);

        return AttendanceWriteException::unconfirmed($detail, $previous);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array{user_id: string, type: string}  $context
     * @return array{id: int|string, check_time: string, terminal_id?: string|null}
     */
    private function section(array $body, string $key, array $context): array
    {
        $section = $body[$key] ?? null;
        if (! is_array($section)
            || ! (is_int($section['id'] ?? null) || is_string($section['id'] ?? null))
            || ! is_string($section['check_time'] ?? null)
            || strtotime($section['check_time']) === false) {
            throw $this->unconfirmed("respuesta 201 sin «{$key}» válido", $context);
        }

        return $section;
    }

    /**
     * @param  array{user_id: string, type: string}  $context
     */
    private function rejected(Response $response, string $detail, array $context): AttendanceWriteException
    {
        // Sin el cuerpo completo ni cabeceras: solo estado y código de error de Odoo.
        $code = $response->json('code');
        Log::warning('Fichajes: Odoo rechazó la petición', [
            ...$context,
            'status' => $response->status(),
            'code' => is_string($code) ? $code : null,
        ]);

        return AttendanceWriteException::unavailable("{$detail} ({$response->status()})");
    }
}
