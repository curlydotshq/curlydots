<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Data\AuthenticatedUserData;
use App\Modules\Auth\Data\UserPasswordUpdateResponseData;
use App\Modules\Auth\Data\UserProfileUpdateResponseData;
use App\Modules\Auth\Requests\UpdateUserEmailRequest;
use App\Modules\Auth\Requests\UpdateUserNameRequest;
use App\Modules\Auth\Requests\UpdateUserPasswordRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ApiUserProfileSettingsController extends Controller
{
    public function updateName(UpdateUserNameRequest $request): UserProfileUpdateResponseData
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        $validated = $request->validated();

        $user->forceFill([
            'name' => $validated['name'],
        ])->save();

        return new UserProfileUpdateResponseData(
            data: AuthenticatedUserData::fromModel($user->fresh()),
            message: 'Username updated successfully.',
        );
    }

    public function updateEmail(UpdateUserEmailRequest $request): UserProfileUpdateResponseData
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        $validated = $request->validated();

        $email = (string) $validated['email'];

        if ((bool) config('fortify.lowercase_usernames')) {
            $email = Str::lower($email);
        }

        $hasNewEmail = $user->email !== $email;
        $user->changeEmail($email);

        $sendsVerification = $hasNewEmail && config('billing.enabled');
        if ($sendsVerification) {
            $user->sendEmailVerificationNotification();
        }

        return new UserProfileUpdateResponseData(
            data: AuthenticatedUserData::fromModel($user->fresh()),
            message: $sendsVerification
                ? "Email address updated. We sent a confirmation link to {$email}."
                : 'Email address updated successfully.',
        );
    }

    /**
     * Someone who switches the emails on again is only told about what is found from then on.
     */
    public function updateNotifications(Request $request): UserProfileUpdateResponseData
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        $request->validate(['translation_qa_emails' => ['required', 'boolean']]);
        $isEnabled = $request->boolean('translation_qa_emails');

        $user->forceFill([
            'translation_qa_emails' => $isEnabled,
            ...$isEnabled && ! $user->translation_qa_emails ? ['translation_qa_emails_enabled_at' => now()] : [],
        ])->save();

        return new UserProfileUpdateResponseData(
            data: AuthenticatedUserData::fromModel($user->fresh()),
            message: 'Notification settings updated successfully.',
        );
    }

    public function updatePassword(UpdateUserPasswordRequest $request): UserPasswordUpdateResponseData
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        $validated = $request->validated();

        $user->forceFill([
            'password' => $validated['password'],
        ])->save();

        return new UserPasswordUpdateResponseData(
            message: 'Password updated successfully.',
        );
    }
}
