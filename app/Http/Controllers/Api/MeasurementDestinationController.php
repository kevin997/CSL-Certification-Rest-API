<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\MeasurementDestination;
use App\Services\Measurement\DestinationDiagnostics;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MeasurementDestinationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->reply($this->destinations($this->space($request))
            ->select(['id', 'provider', 'destination_id', 'name', 'events'])
            ->orderBy('id')->get()->map($this->settings(...)));
    }

    public function store(Request $request): JsonResponse
    {
        $space = $this->space($request);
        $provider = $request->validate(['provider' => ['required', 'string', Rule::in(array_keys(MeasurementDestination::PROVIDER_ID_PATTERNS))]])['provider'];
        $input = $request->validate($this->rules(false, $provider) + [
            'provider' => ['required', Rule::in([$provider])],
            'destination_id' => ['required', 'string', 'regex:'.MeasurementDestination::PROVIDER_ID_PATTERNS[$provider], Rule::unique('measurement_destinations')->where('provider', $provider)->where('environment_id', $space->id)],
        ]);
        $draft = new MeasurementDestination;
        try {
            $draft->forceFill(array_intersect_key($input, array_flip(['provider', 'destination_id', 'name', 'events', 'access_token'])) + ['environment_id' => $space->id])->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['destination_id' => __('This destination is already configured in this space.')]);
        }

        return $this->reply($this->settings($draft), 201);
    }

    public function update(Request $request, int $destination): JsonResponse
    {
        $draft = $this->destinations($this->space($request))->findOrFail($destination);
        $input = $request->validate($this->rules(true, $draft->provider) + ['provider' => 'prohibited', 'destination_id' => 'prohibited']);
        $draft->forceFill(array_intersect_key($input, array_flip(['name', 'events', 'access_token'])))->save();

        return $this->reply($this->settings($draft));
    }

    public function destroy(Request $request, int $destination): Response
    {
        $this->destinations($this->space($request))->findOrFail($destination)->delete();

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    public function diagnose(Request $request, int $destination, DestinationDiagnostics $diagnostics): JsonResponse
    {
        $space = $this->space($request);
        $draft = $this->destinations($space)->findOrFail($destination);
        $input = $request->validate([
            'environment_id' => 'prohibited',
            'event' => ['required', 'string', Rule::in($draft->events)],
            'test_code' => [...(in_array($draft->provider, ['meta', 'tiktok'], true) ? ['required'] : ['nullable']), 'string', 'max:100', 'regex:/\A[A-Za-z0-9_-]+\z/'],
        ]);

        return $this->reply(['result' => $diagnostics->check($space, $draft, $input['event'], $input['test_code'] ?? null)]);
    }

    private function rules(bool $partial, string $provider): array
    {
        $required = $partial ? ['sometimes', 'required'] : ['required'];

        return [
            'name' => [...$required, 'string', 'max:100'],
            'events' => [...$required, 'array', 'list', 'min:1', in_array($provider, ['google_ads', 'linkedin'], true) ? 'max:1' : 'max:4'],
            'events.*' => ['required', 'string', 'distinct:strict', Rule::in(MeasurementDestination::META_EVENTS)],
            'access_token' => [...$required, 'string', 'min:16', 'max:4096', 'regex:/\A[A-Za-z0-9._~+=\/-]+\z/'],
            'environment_id' => 'prohibited',
            'enabled' => 'prohibited',
            'status' => 'prohibited',
        ];
    }

    private function space(Request $request): Environment
    {
        $context = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        $space = $context instanceof EnvironmentContext ? $context->environment : null;
        abort_unless($space && ! $space->is_demo && (int) $space->owner_id === (int) $request->user()?->id, 403);

        return $space;
    }

    private function destinations(Environment $space): Builder
    {
        return MeasurementDestination::query()->where('environment_id', $space->id);
    }

    private function settings(MeasurementDestination $draft): array
    {
        return $draft->only(['id', 'provider', 'destination_id', 'name', 'events']) + [
            'has_token' => true,
            'status' => 'draft',
        ];
    }

    private function reply(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}

