<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Fortify\CreateNewUser;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Sign in for the mobile app with a personal access token (Sanctum).
 *
 * - Same accounts, password rules and two-factor codes as the website.
 * - Wrong email and wrong password give the same answer (no account probing).
 * - Sign-in is limited to 5 tries a minute per email + IP (throttle:api-auth).
 * - The token is shown once; the app keeps it in the phone's secure storage.
 *   It expires after config('sanctum.expiration') minutes.
 * - Signing in merges the guest cart and wishlist (X-Guest-Token) into the account.
 */
class AuthController extends Controller
{
    /** Tokens kept per account; older ones are revoked on a new sign-in. */
    private const MAX_TOKENS = 10;

    public function register(Request $request, CreateNewUser $creator): JsonResponse
    {
        $device = $this->device($request);
        $user = $creator->create($request->only(['name', 'email', 'password', 'password_confirmation']));

        // Verification email and the guest basket merge (MergeGuestBasket).
        event(new Registered($user));

        return response()->json(['data' => $this->issue($user, $device)], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:10'],
            'recovery_code' => ['nullable', 'string', 'max:50'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => __('api.failed')]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => __('api.blocked')]);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $this->checkTwoFactor($user, $data['code'] ?? null, $data['recovery_code'] ?? null);
        }

        event(new Login('sanctum', $user, false));

        return response()->json(['data' => $this->issue($user, $data['device_name'])]);
    }

    /** Revokes only this phone's token. */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['message' => __('api.signed_out')]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => self::profile($request->user())]);
    }

    /** Same answer whether or not the email has an account. */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        Password::broker(config('fortify.passwords'))->sendResetLink($request->only('email'));

        return response()->json(['message' => __('api.reset_link')]);
    }

    public static function profile(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'email_verified' => $user->hasVerifiedEmail(),
        ];
    }

    private function device(Request $request): string
    {
        return (string) $request->validate(['device_name' => ['required', 'string', 'max:100']])['device_name'];
    }

    private function issue(User $user, string $device): array
    {
        $token = $user->createToken($device, ['shop']);

        $user->tokens()
            ->where('id', '<', $token->accessToken->getKey())
            ->orderByDesc('id')
            ->skip(self::MAX_TOKENS - 1)
            ->take(PHP_INT_MAX)
            ->get()
            ->each->delete();

        return ['token' => $token->plainTextToken, 'user' => self::profile($user)];
    }

    private function checkTwoFactor(User $user, ?string $code, ?string $recovery): void
    {
        if (blank($code) && blank($recovery)) {
            // The app shows the code field and sends the same request again with `code`.
            throw new HttpResponseException(response()->json([
                'message' => __('api.two_factor_required'),
                'two_factor' => true,
                'errors' => ['code' => [__('api.two_factor_required')]],
            ], 422));
        }

        if (filled($code)) {
            try {
                $valid = app(TwoFactorAuthenticationProvider::class)->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code);
            } catch (Throwable) {
                $valid = false; // a damaged secret must not become a 500
            }

            if ($valid) {
                return;
            }
        } else {
            $match = collect($user->recoveryCodes())->first(fn (string $c): bool => hash_equals($c, (string) $recovery));

            if ($match !== null) {
                $user->replaceRecoveryCode($match);

                return;
            }
        }

        throw ValidationException::withMessages(['code' => __('api.two_factor_invalid')]);
    }
}
