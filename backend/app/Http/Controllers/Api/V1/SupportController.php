<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportController extends Controller
{
    /** POST /support/tickets {subject, body} → {id} */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'body' => ['required', 'string', 'min:10', 'max:5000'],
        ]);
        $ticket = Ticket::create(['customer_id' => $request->user()->id, 'subject' => trim($data['subject']), 'body' => trim($data['body'])]);

        return response()->json(['id' => (string) $ticket->id, 'message' => 'پیام شما ثبت شد. پاسخ را در همین بخش می‌بینید.'], 201);
    }
}
