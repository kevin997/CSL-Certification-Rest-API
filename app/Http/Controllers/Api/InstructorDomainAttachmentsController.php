<?php

namespace App\Http\Controllers\Api;

use App\Models\DomainAttachmentRequest;
use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Support\Tenancy\AttachmentHostname;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InstructorDomainAttachmentsController
{
    private function space(Request $request): Environment
    {
        $space = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE)->environment;
        $user = $request->user();
        abort_unless((int) $space->owner_id === (int) $user->id || EnvironmentUser::query()
            ->where('environment_id', $space->id)->where('user_id', $user->id)
            ->whereIn('role', ['owner', 'admin'])->exists(), 403);

        return $space;
    }

    private static function present(DomainAttachmentRequest $item): array
    {
        return ['hostname' => $item->hostname, 'status' => $item->status, 'dns_records' => $item->dns_records ?? []];
    }

    public function index(Request $request): JsonResponse
    {
        $space = $this->space($request);

        return response()->json(['data' => DomainAttachmentRequest::where('environment_id', $space->id)
            ->orderBy('hostname')->get()->map(self::present(...))->values()])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $space = $this->space($request);
        $validated = $request->validate(['hostname' => 'required|string|max:253', 'environment_id' => 'prohibited']);
        $host = strtolower(trim($validated['hostname']));
        if (! AttachmentHostname::accepts($host)) {
            throw ValidationException::withMessages(['hostname' => ['Enter an available public hostname, without a URL or path.']]);
        }

        // Requests are not routing records. Never publish aliases or change the primary hostname here.
        return DB::transaction(function () use ($space, $host) {
            Environment::whereKey($space->id)->lockForUpdate()->firstOrFail();
            abort_if(AttachmentHostname::belongsToAnotherSpace($host, $space->id), 409, 'Domain unavailable.');
            $existing = DomainAttachmentRequest::where('hostname', $host)->first();
            if (! $existing) {
                abort_if(DomainAttachmentRequest::where('environment_id', $space->id)->count() >= 25, 422, 'Domain request limit reached.');
            }
            $item = $existing ?? DomainAttachmentRequest::query()->createOrFirst(['hostname' => $host], ['environment_id' => $space->id]);
            abort_if((int) $item->environment_id !== (int) $space->id, 409, 'Domain unavailable.');

            return response()->json(['data' => self::present($item)], $item->wasRecentlyCreated ? 201 : 200)->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
