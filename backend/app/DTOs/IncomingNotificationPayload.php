<?php

declare(strict_types=1);

namespace App\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Mensaje de `notifications.ingest`, ya comprobado contra lo que admite la tabla `notifications`.
 *
 * Lo que no se puede guardar lanza aquí InvalidArgumentException y el mensaje se descarta con su
 * registro. Si llegara a la base daría un QueryException, que el consumidor toma por un fallo de
 * infraestructura: el mensaje volvería a la cola una y otra vez.
 */
readonly class IncomingNotificationPayload
{
    private const SEVERITIES = ['critical', 'high', 'medium', 'low', 'info'];

    private const SCOPES = ['user', 'dashboard', 'both'];

    /**
     * Una ruta de la aplicación de destino o una dirección http(s). `//sitio` y `/\\sitio` no son rutas:
     * el navegador los lee como otra dirección, también con un salto de línea por medio.
     */
    private const LINK = '~^(/(?![/\\\\])|https?://)[^\x00-\x1F\x7F]*$~iD';

    public string $app;

    public string $type;

    /** Vacío solo con scope=dashboard: los avisos comunes no tienen destinatario. */
    public string $recipientKeycloakId;

    public string $title;

    public string $body;

    public ?string $titleKey;

    public ?string $bodyKey;

    /** @var array<string, scalar|null> */
    public array $params;

    public ?string $severity;

    public ?string $url;

    /** Traía un enlace que no se admite: el aviso se guarda sin él. */
    public bool $urlRejected;

    /** @var list<string> */
    public array $channels;

    public ?array $metadata;

    /** Null si no llega o no es una fecha: vale la de recepción. */
    public ?CarbonImmutable $createdAt;

    public bool $isCritical;

    public string $scope;

    /** @throws InvalidArgumentException */
    private function __construct(array $data)
    {
        $data = self::withoutNulls($data);

        $this->app = $this->text($data, 'app', 64) ?? throw new InvalidArgumentException('app es obligatorio');
        $this->type = $this->text($data, 'type', 128) ?? throw new InvalidArgumentException('type es obligatorio');
        $this->scope = $this->oneOf($data, 'scope', self::SCOPES) ?? 'user';
        $this->severity = $this->oneOf($data, 'severity', self::SEVERITIES);

        $this->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : null;
        $this->recipientKeycloakId = $this->text($data, 'recipient_keycloak_id', 255)
            ?? $this->text($this->metadata ?? [], 'recipient_keycloak_id', 255)
            ?? '';

        if ($this->recipientKeycloakId === '' && $this->scope !== 'dashboard') {
            throw new InvalidArgumentException('recipient_keycloak_id es obligatorio salvo con scope=dashboard');
        }

        // El título es texto para leer: recortado se entiende; perder el aviso, no.
        $this->title = Str::limit($this->text($data, 'title') ?? '', 199, '…');
        $this->body = $this->text($data, 'body') ?? '';
        $this->titleKey = $this->text($data, 'title_key', 200);
        $this->bodyKey = $this->text($data, 'body_key', 200);
        $url = $this->text($data, 'url', 2048);
        $this->urlRejected = $url !== null && preg_match(self::LINK, $url) !== 1;
        $this->url = $this->urlRejected ? null : $url;
        $this->params = $this->readableParams($data['params'] ?? null);
        $this->channels = is_array($data['channels'] ?? null)
            ? array_values(array_filter($data['channels'], is_string(...)))
            : ['app'];
        $this->createdAt = $this->date($data['created_at'] ?? null);
        $this->isCritical = (bool) ($data['is_critical'] ?? false);
    }

    /** @throws InvalidArgumentException */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    /**
     * PostgreSQL no admite el carácter nulo en texto ni en jsonb, tampoco en el nombre de una clave.
     */
    public static function withoutNulls(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            $clean[is_string($key) ? str_replace("\0", '', $key) : $key] = match (true) {
                is_string($value) => str_replace("\0", '', $value),
                is_array($value) => self::withoutNulls($value),
                default => $value,
            };
        }

        return $clean;
    }

    /**
     * Texto de un campo, o null si falta o está vacío.
     *
     * @throws InvalidArgumentException si no es texto o no cabe en su columna
     */
    private function text(array $data, string $key, ?int $max = null): ?string
    {
        $value = $data[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (! is_string($value)) {
            throw new InvalidArgumentException("{$key} tiene que ser texto");
        }
        if ($max !== null && mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$key} pasa de {$max} caracteres");
        }

        return $value;
    }

    /**
     * @param  list<string>  $allowed
     *
     * @throws InvalidArgumentException
     */
    private function oneOf(array $data, string $key, array $allowed): ?string
    {
        $value = $this->text($data, $key);

        if ($value !== null && ! in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("{$key} tiene que ser uno de: ".implode(', ', $allowed));
        }

        return $value;
    }

    /**
     * Los parámetros se intercalan en textos y enlaces: una lista se une con comas y lo que no se
     * puede leer se descarta. AMQP manda un objeto vacío (stdClass) cuando no hay ninguno.
     *
     * @return array<string, scalar|null>
     */
    private function readableParams(mixed $params): array
    {
        $readable = [];

        foreach (is_array($params) || is_object($params) ? (array) $params : [] as $key => $value) {
            if (is_array($value) && $value !== [] && array_filter($value, is_scalar(...)) === $value) {
                $value = implode(', ', $value);
            }
            if ($value === null || is_scalar($value)) {
                $readable[(string) $key] = $value;
            }
        }

        return $readable;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }

        // Fuera de estos años PostgreSQL no entiende la fecha escrita.
        return $date->year >= 1970 && $date->year <= 9999 ? $date : null;
    }
}
