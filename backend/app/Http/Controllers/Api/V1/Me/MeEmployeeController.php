<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Me;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Me\UpdateMeEmployeeRequest;
use App\Services\Profile\EmployeeProfileService;
use Illuminate\Http\JsonResponse;

// ODOO_BRIDGE — Controlador temporal que almacena sobreescrituras del perfil de
// empleado en una tabla local hasta que Odoo proporcione un API de escritura.
// Eliminar junto con UpdateMeEmployeeRequest, EmployeeProfileService, EmployeeProfileWriter,
// la migración employee_profile_overrides y la lógica de merge en EmployeeProfileReader
// cuando la integración esté completa.
final class MeEmployeeController extends Controller
{
    public function __construct(
        private readonly EmployeeProfileService $profiles,
    ) {}

    public function update(UpdateMeEmployeeRequest $request): JsonResponse
    {
        $data = $request->validated();

        $this->profiles->update((string) $request->user()->id, $data);

        return response()->json(['data' => $data]);
    }
}
