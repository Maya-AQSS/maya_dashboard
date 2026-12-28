<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\DTOs\AlertAudienceDto;
use App\Services\Contracts\AlertAudienceServiceInterface;
use App\Services\Contracts\AlertAudienceValidatorInterface;
use Illuminate\Validation\ValidationException;

final class AlertAudienceService implements AlertAudienceServiceInterface
{
    /** @var list<string> */
    public const INPUT_KEYS = [
        'notify_all',
        'audience_kind',
        'academic_level',
        'audience_study_type_id',
        'audience_study_id',
        'audience_module_id',
        'audience_team_id',
    ];

    public function __construct(
        private readonly AlertAudienceValidatorInterface $validator,
    ) {}

    public function attributesForPersist(string $creatorId, array $validated): array
    {
        $validated['notify_all'] ??= ! $this->targetsGroup($validated);

        if (! $validated['notify_all'] && blank($validated['audience_kind'] ?? null)) {
            throw ValidationException::withMessages([
                'audience_kind' => [__('validation.required', ['attribute' => 'audience_kind'])],
            ]);
        }

        $this->validator->assertCreatorOwnsAudience($creatorId, $validated);

        // Non-audience fields pass through; the audience is persisted as a single
        // value object into the JSONB `audience` column (App\Casts\AsAudience).
        $content = array_diff_key($validated, array_flip(self::INPUT_KEYS));
        $content['audience'] = AlertAudienceDto::fromValidatedInput($validated);

        return $content;
    }

    public function attributesForUpdate(string $creatorId, array $validated, AlertAudienceDto $current): array
    {
        if (! $this->containsAudienceInput($validated)) {
            return array_diff_key($validated, array_flip(self::INPUT_KEYS));
        }

        // Elegir un grupo sin decir `notify_all` acota la alerta, aunque hasta ahora fuera para todos.
        if ($this->targetsGroup($validated)) {
            $validated['notify_all'] ??= false;
        }

        return $this->attributesForPersist($creatorId, array_merge($current->toApiArray(), $validated));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function targetsGroup(array $data): bool
    {
        return array_filter(array_diff_key(
            array_intersect_key($data, array_flip(self::INPUT_KEYS)),
            ['notify_all' => true],
        )) !== [];
    }

    public function containsAudienceInput(array $data): bool
    {
        foreach (self::INPUT_KEYS as $key) {
            if (array_key_exists($key, $data)) {
                return true;
            }
        }

        return false;
    }
}
