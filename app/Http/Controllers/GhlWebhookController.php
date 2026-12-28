<?php

namespace App\Http\Controllers;

use App\Http\Requests\GhlWebhookRequest;
use App\Jobs\NotifySlackOfEvent;
use App\Models\Event;
use App\Services\Ghl\GhlEventMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GhlWebhookController extends Controller
{
    public function __invoke(GhlWebhookRequest $request, GhlEventMapper $mapper): JsonResponse
    {
        $attributes = $mapper->map($request->validated());

        // The queue lives in the same database, so the row and its job are
        // saved together or not at all.
        $isNew = DB::transaction(function () use ($attributes) {
            // Idempotency: the unique index on (source, external_id) makes a
            // repeated delivery return the existing row instead of a new one.
            $event = Event::createOrFirst(
                ['source' => $attributes['source'], 'external_id' => $attributes['external_id']],
                $attributes,
            );

            if ($event->wasRecentlyCreated) {
                // Post to Slack from the queue so GHL gets its response immediately.
                NotifySlackOfEvent::dispatch($event);
            }

            return $event->wasRecentlyCreated;
        });

        return response()->json(['status' => $isNew ? 'accepted' : 'duplicate']);
    }
}
