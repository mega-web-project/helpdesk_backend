<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ForgotPasswordRequest;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Requests\Api\V1\Auth\ResetPasswordRequest;
use App\Models\ApiToken;
use App\Models\Profile;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::query()->create([
            'name' => (string) $request->string('fullName'),
            'email' => (string) $request->string('email'),
            'password' => (string) $request->string('password'),
        ]);

        $profile = Profile::query()->create([
            'user_id' => $user->getKey(),
            'full_name' => (string) $request->string('fullName'),
            'email' => $user->email,
            'department_id' => $request->input('departmentId'),
            'location' => $request->input('location'),
        ]);

        UserRole::query()->create([
            'user_id' => $user->getKey(),
            'role' => 'employee',
        ]);

        $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'message' => 'Account created. Verify your email to continue.',
            'data' => [
                'user' => $this->userPayload($user, $profile, ['employee']),
                'requires_verification' => true,
            ],
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email'))->first();

        if (! $user || ! Hash::check((string) $request->string('password'), $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'The provided credentials are incorrect.',
            ], 422);
        }

        if (! $user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'message' => 'Please verify your email address before signing in.',
                'data' => [
                    'requires_verification' => true,
                ],
            ], 403);
        }

        $profile = $user->profile()->first();
        $roles = $user->roles()->pluck('role')->all();
        $token = $this->issueToken($user, $request->boolean('remember') ? 'remembered-session' : 'session', $request->boolean('remember'));

        $userPayload = $this->userPayload($user, $profile, $roles);

        return response()->json([
            'success' => true,
            'message' => 'Signed in successfully.',
            'token' => $token['plainTextToken'],
            'token_type' => 'Bearer',
            'user' => $userPayload,
            'data' => [
                'token' => $token['plainTextToken'],
                'token_type' => 'Bearer',
                'user' => $userPayload,
                'email_verified' => true,
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $user?->profile()->first();
        $roles = $user ? $user->roles()->pluck('role')->all() : [];

        return response()->json([
            'success' => true,
            'data' => [
                'userId' => $user?->getKey(),
                'profile' => $profile ? $this->profilePayload($profile) : null,
                'departmentName' => $profile?->department?->name,
                'roles' => $roles,
            ],
        ]);
    }

    public function updateMe(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'fullName' => ['required', 'string', 'max:120'],
            'jobTitle' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'departmentId' => ['nullable', 'uuid', 'exists:departments,id'],
            'location' => ['nullable', 'string', 'max:120'],
        ]);

        $user->forceFill([
            'name' => $data['fullName'],
        ])->save();

        $profile = $user->profile()->first();
        if ($profile) {
            $profile->forceFill([
                'full_name' => $data['fullName'],
                'job_title' => $data['jobTitle'] ?? null,
                'phone' => $data['phone'] ?? null,
                'department_id' => $data['departmentId'] ?? null,
                'location' => $data['location'] ?? null,
            ])->save();
        } else {
            $profile = Profile::query()->create([
                'user_id' => $user->getKey(),
                'full_name' => $data['fullName'],
                'email' => $user->email,
                'job_title' => $data['jobTitle'] ?? null,
                'phone' => $data['phone'] ?? null,
                'department_id' => $data['departmentId'] ?? null,
                'location' => $data['location'] ?? null,
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'userId' => (string) $user->getKey(),
                'profile' => $this->profilePayload($profile),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $bearer = $request->bearerToken();

        if ($bearer) {
            ApiToken::query()
                ->where('token_hash', hash('sha256', $bearer))
                ->update(['revoked_at' => now()]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Signed out successfully.',
        ]);
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $status = Password::sendResetLink($request->only('email'));

        return $status === Password::RESET_LINK_SENT
            ? response()->json([
                'success' => true,
                'message' => __($status),
            ])
            : response()->json([
                'success' => false,
                'message' => __($status),
            ], 422);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = User::query()->where('email', $request->string('email'))->first();

        if (! $user) {
            return response()->json([
                'success' => true,
                'message' => 'If the email exists, a verification link has been sent.',
            ]);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => true,
                'message' => 'Email already verified.',
            ]);
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'message' => 'Verification email sent.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                ])->setRememberToken(Str::random(60));
                $user->save();
            }
        );

        return $status === Password::PASSWORD_RESET
            ? response()->json([
                'success' => true,
                'message' => __($status),
            ])
            : response()->json([
                'success' => false,
                'message' => __($status),
            ], 422);
    }

    public function verifyEmail(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = User::query()->findOrFail($id);

        if (! hash_equals($hash, sha1($user->email))) {
            abort(403);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return redirect()->away($frontend.'/?verified=1');
    }

    public function sendVerificationNotification(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => true,
                'message' => 'Email already verified.',
            ]);
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'message' => 'Verification email sent.',
        ]);
    }

    public function uploadMyAvatar(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'avatar' => ['required', 'image', 'max:5120'],
        ]);

        $profile = $user->profile()->first();
        if (! $profile) {
            $profile = Profile::query()->create([
                'user_id' => $user->getKey(),
                'full_name' => $user->name,
                'email' => $user->email,
            ]);
        }

        $file = $request->file('avatar');
        $extension = $file?->extension() ?: 'jpg';
        $path = $file->storeAs(
            'avatars/'.$user->getKey(),
            Str::uuid().'.'.$extension,
            's3'
        );

        if ($profile->avatar_path && $profile->avatar_path !== $path) {
            Storage::disk('s3')->delete($profile->avatar_path);
        }

        $profile->forceFill([
            'avatar_path' => $path,
        ])->save();

        return response()->json([
            'success' => true,
            'data' => [
                'avatar_url' => $this->avatarUrl($path),
                'profile' => $this->profilePayload($profile->fresh()),
            ],
        ]);
    }

    public function myAvatar(Request $request)
    {
        $profile = $request->user()?->profile()->first();
        if (! $profile || ! $profile->avatar_path || ! Storage::disk('s3')->exists($profile->avatar_path)) {
            abort(404);
        }

        return Storage::disk('s3')->response($profile->avatar_path);
    }

    public function deleteMyAvatar(Request $request): JsonResponse
    {
        $profile = $request->user()?->profile()->first();
        if ($profile && $profile->avatar_path) {
            Storage::disk('s3')->delete($profile->avatar_path);
            $profile->forceFill(['avatar_path' => null])->save();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'profile' => $profile ? $this->profilePayload($profile->fresh()) : null,
            ],
        ]);
    }

    private function userPayload(User $user, ?Profile $profile, array $roles): array
    {
        return [
            'id' => (string) $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'profile' => $profile ? $this->profilePayload($profile) : null,
            'roles' => $roles,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
        ];
    }

    private function profilePayload(Profile $profile): array
    {
        return [
            'id' => (string) $profile->user_id,
            'user_id' => (string) $profile->user_id,
            'full_name' => $profile->full_name,
            'email' => $profile->email,
            'job_title' => $profile->job_title,
            'phone' => $profile->phone,
            'department_id' => $profile->department_id,
            'avatar_url' => $this->avatarUrl($profile->avatar_path),
            'location' => $profile->location,
        ];
    }

    private function avatarUrl(?string $path): ?string
    {
        return $path ? Storage::disk('s3')->url($path) : null;
    }

    private function issueToken(User $user, string $name, bool $remember): array
    {
        $plainTextToken = Str::random(64);

        $token = $user->apiTokens()->create([
            'name' => $name,
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => $remember ? now()->addDays(30) : now()->addDay(),
        ]);

        return [
            'plainTextToken' => $plainTextToken,
            'token' => $token,
        ];
    }
}







