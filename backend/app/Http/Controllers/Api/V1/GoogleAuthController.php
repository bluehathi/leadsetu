<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\RegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GoogleAuthController extends Controller
{
    public function redirect(Request $request): RedirectResponse
    {
        $mode = $request->query('mode') === 'register' ? 'register' : 'login';

        $clientId = config('services.google.client_id');
        $clientSecret = config('services.google.client_secret');
        $redirectUri = config('services.google.redirect');

        if (! $clientId || ! $clientSecret || ! $redirectUri) {
            return $this->redirectWithError($mode, 'Google sign-in is not configured on the server.');
        }

        if ($mode === 'register' && ! config('auth.registration_enabled')) {
            return $this->redirectWithError($mode, 'Sign-up is currently closed.');
        }

        $state = Crypt::encryptString(json_encode([
            'flow' => 'google_auth',
            'mode' => $mode,
            'nonce' => Str::random(24),
            'exp' => now()->addMinutes(10)->timestamp,
        ]));

        $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account',
        ]);

        return redirect()->away($authUrl);
    }

    public function callback(Request $request, RegistrationService $registration): RedirectResponse
    {
        $mode = 'login';

        try {
            $stateRaw = (string) $request->query('state', '');
            $state = json_decode(Crypt::decryptString($stateRaw), true, 512, JSON_THROW_ON_ERROR);
            $mode = ($state['mode'] ?? 'login') === 'register' ? 'register' : 'login';

            if (($state['exp'] ?? 0) < now()->timestamp) {
                return $this->redirectWithError($mode, 'Google sign-in session expired. Please try again.');
            }
        } catch (Throwable) {
            return $this->redirectWithError($mode, 'Invalid Google sign-in state. Please try again.');
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return $this->redirectWithError($mode, 'Google sign-in was cancelled or failed.');
        }

        try {
            $tokenResp = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'code' => (string) $request->query('code'),
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
                'redirect_uri' => config('services.google.redirect'),
                'grant_type' => 'authorization_code',
            ]);

            if (! $tokenResp->successful()) {
                Log::warning('Google OAuth token exchange failed', ['status' => $tokenResp->status()]);
                return $this->redirectWithError($mode, 'Could not verify Google login. Please try again.');
            }

            $accessToken = $tokenResp->json('access_token');
            if (! $accessToken) {
                return $this->redirectWithError($mode, 'Google did not return an access token.');
            }

            $userResp = Http::withToken($accessToken)->get('https://openidconnect.googleapis.com/v1/userinfo');
            if (! $userResp->successful()) {
                return $this->redirectWithError($mode, 'Could not fetch Google profile information.');
            }

            $profile = $userResp->json();
            $email = Str::lower(trim((string) ($profile['email'] ?? '')));
            $emailVerified = (bool) ($profile['email_verified'] ?? false);
            $name = trim((string) ($profile['name'] ?? ''));

            if ($email === '' || ! $emailVerified) {
                return $this->redirectWithError($mode, 'A verified Google email address is required.');
            }

            $user = User::where('email', $email)->with('workspace')->first();

            if ($user) {
                if ($user->workspace && ! $user->workspace->is_active) {
                    return $this->redirectWithError($mode, 'This workspace has been deactivated.');
                }

                if (! $user->email_verified_at) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }
            } else {
                if (! config('auth.registration_enabled')) {
                    return $this->redirectWithError($mode, 'No account found for this email, and sign-up is currently closed.');
                }

                $displayName = $name !== '' ? Str::limit($name, 255, '') : Str::before($email, '@');
                $user = $registration->register([
                    'name' => $displayName,
                    'email' => $email,
                    'password' => Str::random(40),
                ], true);
            }

            Auth::guard('web')->login($user, true);
            $request->session()->regenerate();

            return redirect()->away(rtrim((string) config('app.frontend_url'), '/') . '/');
        } catch (Throwable $e) {
            Log::error('Google OAuth login failed: ' . $e->getMessage());
            return $this->redirectWithError($mode, 'Google sign-in failed. Please try again.');
        }
    }

    public static function isGoogleAuthState(string $state): bool
    {
        if ($state === '') {
            return false;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($state), true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) && ($decoded['flow'] ?? null) === 'google_auth';
        } catch (Throwable) {
            return false;
        }
    }

    private function redirectWithError(string $mode, string $message): RedirectResponse
    {
        $path = $mode === 'register' ? '/register' : '/login';
        $base = rtrim((string) config('app.frontend_url'), '/');

        return redirect()->away($base . $path . '?google_error=' . urlencode($message));
    }
}
