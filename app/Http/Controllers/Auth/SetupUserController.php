<?php

namespace App\Http\Controllers\Auth;

use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SetupUserRequest;
use App\Services\User\EmailChangeService;
use App\Services\User\UserSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;

class SetupUserController extends Controller {
    public function __construct(Request $request) {
        $this->ignorePermission = true;
        parent::__construct($request);
    }

    public function show(Request $request) {
        $userRequest = $request->user();
        if ($userRequest->status == FormStatus::ACTIVE) {
            return redirect()->route('dashboard');
        }

        $hasPassword = $userRequest->password != null;
        $isWaiting   = $userRequest->status == FormStatus::PRE_REGISTERED && ($hasPassword);

        return Inertia::render('Auth/SetupUser', [
            'user'        => $userRequest,
            'hasPassword' => $hasPassword,
            'isWaiting'   => $isWaiting,
        ]);
    }

    public function update(SetupUserRequest $request, EmailChangeService $emailChange, UserSessionService $sessions) {
        // Akun undangan hanya mendapat kredensial lewat tautan undangan (SEC-12).
        abort_if($request->user()->isAwaitingActivation(), 403);

        $data = $request->validated();
        DB::beginTransaction();
        $user        = $request->user();
        $hasPassword = $user->password != null;

        $passwordChanged  = isset($data['password']) && (isset($data['current_password']) || ! $hasPassword);
        $data['password'] = $passwordChanged ? Hash::make($data['password']) : $user->password;

        $oldEmail = $user->email;
        $user->fillForUpdate($data);
        $emailChange->handle($user, $oldEmail, $request->session()->getId(), false);
        if ($passwordChanged) {
            $sessions->endSessions($user, $request->session()->getId());
        }
        DB::commit();

        return back();
    }
}
