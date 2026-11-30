<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Models\EventRegistration;
use Illuminate\Http\Request;

class EventController extends Controller
{
    public function index(Request $request)
    {
        $events = Event::query()
            ->with('category')
            ->where('is_active', true)
            ->when($request->query('category'), function ($query, $categorySlug) {
                $query->whereHas('category', fn ($q) => $q->where('slug', $categorySlug));
            })
            ->orderBy('sort_order')
            ->orderBy('starts_at')
            ->get();

        if ($user = $request->user('sanctum')) {
            $eventIds = $events->pluck('id');
            if ($eventIds->isNotEmpty()) {
                $registrations = EventRegistration::where('user_id', $user->id)
                    ->whereIn('event_id', $eventIds)
                    ->where('status', '!=', EventRegistration::STATUS_CANCELLED)
                    ->latest('id')
                    ->get()
                    ->unique('event_id')
                    ->keyBy('event_id');

                $events->each(fn (Event $event) => $event->setRelation('myRegistration', $registrations->get($event->id)));
            }
        }

        return ['data' => EventResource::collection($events)];
    }

    public function show(Request $request, int $id)
    {
        // is_active ikut disaring: kegiatan yang dinonaktifkan admin harus
        // hilang dari detail juga, bukan cuma dari daftar.
        $event = Event::with('category')
            ->where('is_active', true)
            ->findOrFail($id);

        if ($user = $request->user('sanctum')) {
            $registration = EventRegistration::where('user_id', $user->id)
                ->where('event_id', $event->id)
                ->where('status', '!=', EventRegistration::STATUS_CANCELLED)
                ->latest('id')
                ->first();

            $event->setRelation('myRegistration', $registration);
        }

        return new EventResource($event);
    }
}
