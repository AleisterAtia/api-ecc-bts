<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\EventRegistrationResource;
use App\Models\EventRegistration;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    public function index(Request $request)
    {
        $tickets = EventRegistration::where('user_id', $request->user()->id)
            ->with(['event.category', 'order'])
            ->latest()
            ->get();

        return ['data' => EventRegistrationResource::collection($tickets)];
    }

    public function show(Request $request, string $ticket_code)
    {
        $ticket = EventRegistration::where('ticket_code', $ticket_code)
            ->where('user_id', $request->user()->id)
            ->with(['event.category', 'order'])
            ->firstOrFail();

        return new EventRegistrationResource($ticket);
    }
}
