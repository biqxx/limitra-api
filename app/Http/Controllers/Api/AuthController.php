<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApiErrorCode;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\ResendVerificationRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\SignupRequest;
use App\Http\Requests\Auth\VerifyEmailRequest;
use App\Http\Resources\UserResource;
use App\Models\Microstore\Microstore;
use App\Models\User;
use App\Models\User\AuthSession;
use App\Models\User\Profile;
use App\Notifications\LoginNotification;
use App\Notifications\VerifyEmailNotification;
use App\Notifications\WelcomeEmailNotification;
use App\Services\AffiliateService;
use App\Services\Auth\AuthSessionManager;
use App\Services\Auth\PasswordResetService;
use App\Services\Auth\UserStatusService;
use App\Services\Notification\NotificationUnreadCount;
use App\Services\Referral\CustomerReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class AuthController extends BaseController
{
    public function __construct(
        private readonly AuthSessionManager $authSessions,
        private readonly CustomerReferralService $customerReferrals,
        private readonly PasswordResetService $passwordResets,
        private readonly UserStatusService $userStatuses,
    ) {}

    // ═══════════════════════════════════════════════════════════════════════
    //  Public endpoints (no auth required)
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Register a new user (role = user).
     * Sends an email verification OTP before the account is usable.
     */
    #[OA\Post(
        path: '/signup',
        tags: ['Authentication'],
        summary: 'Register a new user',
        description: 'Creates a user account with role=user and sends a six-digit email verification code.',
        parameters: [
            new OA\Parameter(name: 'ref', in: 'query', required: false, description: 'Affiliate referral code', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name', 'email', 'password', 'password_confirmation'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 120, example: 'John Doe'),
                    new OA\Property(property: 'username', type: 'string', maxLength: 50, nullable: true, example: 'johndoe'),
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
                    new OA\Property(property: 'password', type: 'string', minLength: 8, example: 'secret123'),
                    new OA\Property(property: 'password_confirmation', type: 'string', minLength: 8, example: 'secret123'),
                    new OA\Property(property: 'phone', type: 'string', nullable: true, example: '+2348000000000'),
                    new OA\Property(property: 'referral_code', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Account created, verification email sent', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function signup(SignupRequest $request): JsonResponse
    {
        $otp = (string) random_int(100_000, 999_999);
        $referralCode = $request->validated('referral_code') ?? $request->query('ref');
        $attribution = $this->customerReferrals->signupAttribution(
            $referralCode,
            $request->validated('referral_token'),
            $request->validated('email'),
        );

        $user = DB::transaction(function () use ($request, $otp, $attribution) {
            $nameParts = preg_split('/\s+/', trim($request->validated('name')), 2);

            $user = User::create([
                'username' => $request->validated('username') ?: $this->uniqueUsername($request->validated('name')),
                'email' => $request->validated('email'),
                'password' => $request->validated('password'),
                'role' => 'user',
                'referred_by' => $attribution['affiliate_id'] ?? null,
                'email_verification_otp' => Hash::make($otp),
                'email_verification_expires_at' => now()->addMinutes(10),
                'email_verification_sent_at' => now(),
            ]);

            Profile::create([
                'user_id' => $user->id,
                'first_name' => $nameParts[0],
                'last_name' => $nameParts[1] ?? null,
                'phone' => $request->validated('phone'),
            ]);

            $this->customerReferrals->convert($user, $attribution);

            return $user;
        });

        if (($attribution['affiliate_id'] ?? null) !== null) {
            app(AffiliateService::class)->recordReferral($user->id, $attribution['affiliate']);
        }

        $user->notify(new VerifyEmailNotification($otp));

        return $this->success(
            null,
            'Account created. Please check your email for the verification code.',
            201
        );
    }

    /**
     * Verify email address using the OTP sent to the user's inbox.
     */
    #[OA\Post(
        path: '/verify-email',
        tags: ['Authentication'],
        summary: 'Verify email address',
        description: "Validates the six-digit code sent to the user's inbox and activates the account. Returns a JWT on success.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'otp'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
                    new OA\Property(property: 'otp', type: 'string', example: '123456'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Email verified, JWT returned', content: new OA\JsonContent(ref: '#/components/schemas/TokenPayload')),
            new OA\Response(response: 422, description: 'Invalid or expired token', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function verifyEmail(VerifyEmailRequest $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->validated('email')));
        $user = User::whereRaw('LOWER(email) = ?', [$email])
            ->whereNull('email_verified_at')
            ->first();

        if (! $user || ! $user->email_verification_otp) {
            return $this->error('Invalid or expired verification code.', 422);
        }

        if ($user->email_verification_attempts >= 5) {
            return $this->error('Too many invalid attempts. Please request a new code.', 429);
        }

        if (! $user->email_verification_expires_at || now()->isAfter($user->email_verification_expires_at)) {
            $this->clearEmailVerification($user);

            return $this->error('Verification code has expired. Please request a new one.', 422);
        }

        if (! Hash::check($request->validated('otp'), $user->email_verification_otp)) {
            $user->increment('email_verification_attempts');

            return $this->error('Invalid or expired verification code.', 422);
        }

        $user->update([
            'email_verified_at' => now(),
            'email_verification_otp' => null,
            'email_verification_expires_at' => null,
            'email_verification_sent_at' => null,
            'email_verification_attempts' => 0,
        ]);

        if ($this->userStatuses->isDeactivated($user)) {
            return $this->error(
                'This account has been deactivated.',
                403,
                code: ApiErrorCode::AccountDeactivated,
            );
        }

        if ($this->userStatuses->isSuspended($user)) {
            return $this->error(
                'This account is suspended.',
                403,
                code: ApiErrorCode::AccountSuspended,
            );
        }

        $user->notify(new WelcomeEmailNotification);

        $session = $this->createAuthSession($user, $request, 'Verified device');
        $jwtToken = auth('api')->claims(['sid' => $session->id])->login($user);

        return $this->success(
            $this->tokenPayload($jwtToken, $user, $this->authSessions->issueRefreshCredential($session)),
            'Email verified successfully.'
        );
    }

    public function resendVerification(ResendVerificationRequest $request): JsonResponse
    {
        $message = 'If an unverified account exists for this email, a new verification code has been sent.';
        $email = strtolower(trim((string) $request->validated('email')));
        $user = User::whereRaw('LOWER(email) = ?', [$email])
            ->whereNull('email_verified_at')
            ->first();

        if (! $user) {
            return $this->success(null, $message);
        }

        $otp = (string) random_int(100_000, 999_999);

        $user->update([
            'email_verification_otp' => Hash::make($otp),
            'email_verification_expires_at' => now()->addMinutes(10),
            'email_verification_sent_at' => now(),
            'email_verification_attempts' => 0,
        ]);

        $user->notify(new VerifyEmailNotification($otp));

        return $this->success(null, $message);
    }

    /**
     * Authenticate a verified user and return a JWT.
     */
    #[OA\Post(
        path: '/login',
        tags: ['Authentication'],
        summary: 'Login',
        description: 'Authenticates a verified user and returns a JWT access token.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'password'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
                    new OA\Property(property: 'password', type: 'string', example: 'secret123'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Logged in successfully', content: new OA\JsonContent(ref: '#/components/schemas/TokenPayload')),
            new OA\Response(response: 401, description: 'Invalid credentials', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Email not verified', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->only('email', 'password');
        $email = strtolower(trim((string) ($credentials['email'] ?? '')));
        $matchedUser = $email !== '' ? User::whereRaw('LOWER(email) = ?', [$email])->first() : null;
        $credentials['email'] = $matchedUser?->email ?? $email;

        if (! $jwtToken = auth('api')->attempt($credentials)) {
            return $this->error('Invalid credentials.', 401);
        }

        /** @var User $user */
        $user = auth('api')->user();

        if (! $user->email_verified_at) {
            auth('api')->logout();

            return $this->error(
                'Email address not verified. Please check your inbox.',
                403
            );
        }

        if ($this->userStatuses->isDeactivated($user)) {
            auth('api')->logout();

            return $this->error(
                'This account has been deactivated.',
                403,
                code: ApiErrorCode::AccountDeactivated,
            );
        }

        if ($this->userStatuses->isSuspended($user)) {
            auth('api')->logout();

            return $this->error(
                'This account is suspended.',
                403,
                code: ApiErrorCode::AccountSuspended,
            );
        }

        // Queued — does not delay the response.
        $user->notify(new LoginNotification(
            $request->ip() ?? 'unknown',
            $request->userAgent() ?? 'unknown'
        ));

        $session = $this->createAuthSession($user, $request, $request->validated('device_name') ?: 'Unknown device');
        $jwtToken = auth('api')->claims(['sid' => $session->id])->login($user);

        return $this->success(
            $this->tokenPayload($jwtToken, $user->load('profile'), $this->authSessions->issueRefreshCredential($session)),
            'Logged in successfully.'
        );
    }

    /**
     * Invalidate the current JWT (add to blacklist).
     */
    #[OA\Post(
        path: '/logout',
        tags: ['Authentication'],
        summary: 'Logout',
        security: [['bearerAuth' => []]],
        description: 'Invalidates the current JWT and adds it to the blacklist.',
        responses: [
            new OA\Response(response: 200, description: 'Logged out successfully', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function logout(): JsonResponse
    {
        if ($sessionId = auth('api')->payload()->get('sid')) {
            $this->authSessions->revokeById($sessionId, (int) auth('api')->id());
        }
        auth('api')->logout();

        return $this->success(null, 'Logged out successfully.');
    }

    /**
     * Issue a fresh token using the current (still valid) one.
     */
    #[OA\Post(
        path: '/refresh',
        tags: ['Authentication'],
        summary: 'Refresh JWT',
        security: [['bearerAuth' => []]],
        description: 'Issues a new JWT using the currently valid token.',
        responses: [
            new OA\Response(response: 200, description: 'Token refreshed', content: new OA\JsonContent(ref: '#/components/schemas/TokenPayload')),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function refresh(): JsonResponse
    {
        $sessionId = auth('api')->payload()->get('sid');
        $userId = (int) auth('api')->id();
        $newToken = auth('api')->refresh();

        if ($sessionId) {
            $this->authSessions->extend(
                $sessionId,
                $userId,
                (int) auth('api')->factory()->getTTL(),
            );
        }

        return $this->success(
            $this->tokenPayload($newToken, auth('api')->user()),
            'Token refreshed.'
        );
    }

    public function refreshSession(Request $request): JsonResponse
    {
        $credential = $request->validate([
            'refresh_token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ])['refresh_token'];

        return DB::transaction(function () use ($credential): JsonResponse {
            $session = AuthSession::query()
                ->where('refresh_token_hash', hash('sha256', $credential))
                ->whereNull('revoked_at')
                ->where('refresh_expires_at', '>', now())
                ->lockForUpdate()
                ->first();
            $user = $session?->user;
            if (! $user) {
                return $this->error('Session has expired or been revoked.', 401);
            }
            if ($this->userStatuses->isDeactivated($user) || $this->userStatuses->isSuspended($user)) {
                return $this->error('This account is unavailable.', 403);
            }

            $guard = auth('api');
            $token = $guard->claims(['sid' => $session->id])->login($user);
            $session->last_used_at = now();
            $session->expires_at = now()->addMinutes($guard->factory()->getTTL());
            $refresh = $this->authSessions->issueRefreshCredential($session);
            DB::afterCommit(fn () => $this->authSessions->remember($session));

            return $this->success($this->tokenPayload($token, $user, $refresh), 'Session refreshed.');
        }, 3);
    }

    /**
     * Return the authenticated user's profile.
     */
    #[OA\Get(
        path: '/me',
        tags: ['Authentication'],
        summary: 'Get current user',
        security: [['bearerAuth' => []]],
        description: 'Returns the authenticated user with their profile.',
        responses: [
            new OA\Response(response: 200, description: 'Current user', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth('api')->user()->load('profile', 'roles.permissions');
        $storeTypes = Microstore::query()
            ->where('user_id', $user->id)
            ->pluck('type')
            ->all();

        $payload = (new UserResource($user))->resolve($request);
        $payload['has_microstore'] = in_array('microstore', $storeTypes, true);
        $payload['has_celebrity_store'] = in_array('celebrity', $storeTypes, true);
        $payload['unread_notifications_count'] = app(NotificationUnreadCount::class)->get($user);

        return $this->success($payload);
    }

    /**
     * Generate and email a 6-digit OTP for password reset.
     */
    #[OA\Post(
        path: '/forgot-password',
        tags: ['Authentication'],
        summary: 'Request password reset OTP',
        description: "Generates a 6-digit OTP and sends it to the user's email. OTP expires in 15 minutes.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'OTP sent', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->validated('email')));
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        // Always return the same response so callers cannot discover whether
        // an email address belongs to an account.
        if (! $user) {
            return $this->success(null, 'If an account exists for this email, a password reset OTP has been sent.');
        }

        $this->passwordResets->issue($user);

        return $this->success(null, 'If an account exists for this email, a password reset OTP has been sent.');
    }

    /**
     * Verify OTP and set a new password.
     */
    #[OA\Post(
        path: '/reset-password',
        tags: ['Authentication'],
        summary: 'Reset password with OTP',
        description: 'Verifies the OTP sent by forgot-password and sets a new password.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'otp', 'password'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
                    new OA\Property(property: 'otp', type: 'string', example: '123456'),
                    new OA\Property(property: 'password', type: 'string', minLength: 8, example: 'newSecret123'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Password reset successfully', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, description: 'Invalid/expired OTP', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $data = $request->validated();
        $email = strtolower(trim((string) $data['email']));
        $attemptsKey = "password_reset_attempts:{$email}";
        $record = DB::table('password_reset_tokens')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if (! $record) {
            return $this->error('No password reset request found for this email.', 422);
        }

        if ((int) Cache::get($attemptsKey, 0) >= 5) {
            DB::table('password_reset_tokens')->whereRaw('LOWER(email) = ?', [$email])->delete();
            Cache::forget($attemptsKey);

            return $this->error('Too many invalid attempts. Please request a new code.', 429);
        }

        if ($record->expires_at && now()->isAfter($record->expires_at)) {
            DB::table('password_reset_tokens')->whereRaw('LOWER(email) = ?', [$email])->delete();
            Cache::forget($attemptsKey);

            return $this->error('OTP has expired. Please request a new one.', 422);
        }

        if (! Hash::check($data['otp'], $record->token)) {
            $attempts = (int) Cache::get($attemptsKey, 0) + 1;
            Cache::put($attemptsKey, $attempts, now()->addMinutes(15));
            if ($attempts >= 5) {
                DB::table('password_reset_tokens')->whereRaw('LOWER(email) = ?', [$email])->delete();
                Cache::forget($attemptsKey);

                return $this->error('Too many invalid attempts. Please request a new code.', 429);
            }

            return $this->error('Invalid OTP.', 422);
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->firstOrFail();
        $user->update(['password' => Hash::make($data['password'])]);
        $this->authSessions->revokeAll($user);

        DB::table('password_reset_tokens')->whereRaw('LOWER(email) = ?', [$email])->delete();
        Cache::forget($attemptsKey);

        return $this->success(null, 'Password reset successfully. You may now log in.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    //  Private helpers
    // ═══════════════════════════════════════════════════════════════════════

    private function tokenPayload(string $token, mixed $user, ?string $refreshToken = null): array
    {
        if ($user instanceof User) {
            $user->loadMissing('profile', 'roles.permissions');
        }

        return [
            'access_token' => $token,
            ...($refreshToken ? ['refresh_token' => $refreshToken] : []),
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60, // seconds
            'user' => new UserResource($user),
        ];
    }

    private function createAuthSession(User $user, Request $request, string $deviceName): AuthSession
    {
        $session = $user->authSessions()->create([
            'device_name' => $deviceName,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'last_used_at' => now(),
            'expires_at' => now()->addMinutes(auth('api')->factory()->getTTL()),
        ]);

        $this->authSessions->remember($session);

        return $session;
    }

    private function uniqueUsername(string $name): string
    {
        $base = Str::of($name)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', '_')
            ->trim('_')
            ->substr(0, 40)
            ->value() ?: 'user';
        $username = $base;
        $suffix = 1;

        while (User::where('username', $username)->exists()) {
            $username = Str::limit($base, 40, '').'_'.$suffix++;
        }

        return $username;
    }

    private function clearEmailVerification(User $user): void
    {
        $user->update([
            'email_verification_otp' => null,
            'email_verification_expires_at' => null,
            'email_verification_sent_at' => null,
            'email_verification_attempts' => 0,
        ]);
    }
}
