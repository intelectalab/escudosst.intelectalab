<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Core\Http\ApiProblem;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\SetupSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Primeros pasos de la plataforma. Solo el Dueño (middleware platform.owner): son los ajustes de la plataforma.
 *  GET    /internal/setup          pasos y qué falta de cada uno
 *  PUT    /internal/setup/{step}   «Ya lo hice»
 *  DELETE /internal/setup/{step}   quita la marca
 */
final class SetupStepsController extends Controller
{
    public function __construct(private readonly SetupSteps $steps) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->steps->list()])->header('Cache-Control', 'no-store, private');
    }

    public function mark(Request $request, string $step): JsonResponse
    {
        return $this->set($request, $step, true);
    }

    public function unmark(Request $request, string $step): JsonResponse
    {
        return $this->set($request, $step, false);
    }

    private function set(Request $request, string $step, bool $done): JsonResponse
    {
        if (! isset(SetupSteps::STEPS[$step])) {
            throw ApiProblem::notFound('Ese paso no existe.');
        }
        $this->steps->mark($step, $done, (string) $request->user()->id);

        return $this->index();
    }
}
