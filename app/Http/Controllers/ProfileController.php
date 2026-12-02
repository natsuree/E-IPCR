<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdatePasswordRequest;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function show(Request $request): View
    {
        return view('profile.show', ['user' => $request->user()->load(['college', 'department'])]);
    }

    public function updatePassword(UpdatePasswordRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->update(['password' => $request->validated('password')]);
        Audit::log('auth.password_changed', "{$user->name} changed their password.", $user);

        return back()->with('status', 'Your password was changed.');
    }

    /** Set your own e-signature (upload or drawn). Only ever changes the signed-in user's signature. */
    public function updateSignature(\App\Http\Requests\SignatureRequest $request, \App\Services\Signatures $signatures): RedirectResponse
    {
        $request->hasFile('signature')
            ? $signatures->storeUpload($request->user(), $request->file('signature'))
            : $signatures->storeDrawn($request->user(), (string) $request->validated('drawn'));

        return back()->with('status', 'Your e-signature was saved. It will be placed on IPCRs you submit or approve from now on.');
    }

    public function deleteSignature(Request $request, \App\Services\Signatures $signatures): RedirectResponse
    {
        $signatures->remove($request->user());

        return back()->with('status', 'Your e-signature was removed. IPCRs you already signed keep it.');
    }
}
