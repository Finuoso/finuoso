<?php

namespace App\Http\Controllers;

use App\Mail\FeedbackMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class FeedbackController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'contact_mode' => ['required', Rule::in(['account', 'alternate', 'anonymous'])],
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:255', 'required_if:contact_mode,alternate'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $user = $request->user();

        [$submitterName, $submitterEmail] = match ($data['contact_mode']) {
            'account' => [$user->name, $user->email],
            'alternate' => [$data['name'] ?? null, $data['email'] ?? null],
            'anonymous' => [null, null],
        };

        Mail::to(config('finuoso.feedback.email'))->send(new FeedbackMail(
            submitterName: $submitterName,
            submitterEmail: $submitterEmail,
            message: $data['message'],
            anonymous: $data['contact_mode'] === 'anonymous',
        ));

        return redirect()->back()->with('status', 'Thanks — your feedback has been sent.');
    }
}
