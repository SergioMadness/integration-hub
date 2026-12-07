<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class IntegrationAccessController extends Controller
{
    public function index(Request $request): View
    {
        $query = $request->validate(['email' => ['nullable', 'string', 'max:255']]);
        $users = User::query()->when(filled($query['email'] ?? null), fn ($users) => $users->where('email', $query['email']))
            ->orderBy('email')->paginate(25)->withQueryString();

        return view('billing.integration-access', compact('users'));
    }

    public function update(Request $request, string $owner): RedirectResponse
    {
        $data = $request->validate(['allowed' => ['required', 'boolean']]);
        $user = User::where('uuid', $owner)->firstOrFail();
        $user->can_use_own_connections = $data['allowed'];
        $user->save();

        return back()->with('success', 'Доступ к внутренней сети обновлён.');
    }
}
