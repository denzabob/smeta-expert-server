<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\AuthAuditService;
use App\Services\Auth\StepUpService;
use App\Services\Auth\StepUpTokenInvalidException;
use App\Services\Auth\AuthMethodProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class PinAuthController extends Controller
{
    public function __construct(
        private readonly AuthAuditService         $audit,
        private readonly StepUpService            $stepUpService,
        private readonly AuthMethodProfileService  $profileService,
    ) {}
    /**
     * GET /api/auth/pin/status
     *
     * Статус PIN для текущего браузера (вызывается на странице логина, без auth).
     * Проверяет cookie tdid + tds → есть ли доверенное устройство.
     */
    public function status(Request $request): JsonResponse
    {
        $deviceId = $request->cookie('tdid');
        $deviceSecret = $request->cookie('tds');

        if (!$deviceId || !$deviceSecret) {
            return response()->json([
                'pin_enabled' => false,
                'trusted_device_present' => false,
                'requires_password_login' => true,
                'user_name' => null,
                'user_email' => null,
            ]);
        }

        $device = TrustedDevice::findActiveByDeviceId($deviceId);

        if (!$device || !$device->verifySecret($deviceSecret)) {
            return response()->json([
                'pin_enabled' => false,
                'trusted_device_present' => false,
                'requires_password_login' => true,
                'user_name' => null,
                'user_email' => null,
            ]);
        }

        $user = $device->user;

        return response()->json([
            'pin_enabled' => (bool) $user->pin_enabled,
            'trusted_device_present' => true,
            'requires_password_login' => !$user->pin_enabled,
            'user_name' => $user->name,
            'user_email' => $user->email,
        ]);
    }

    /**
     * POST /api/auth/pin/login
     *
     * Вход по PIN (только для доверенных устройств).
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'pin' => 'required|string|size:4',
        ]);

        $deviceId = $request->cookie('tdid');
        $deviceSecret = $request->cookie('tds');

        if (!$deviceId || !$deviceSecret) {
            return response()->json(['message' => 'Устройство не является доверенным'], 403);
        }

        $device = TrustedDevice::findActiveByDeviceId($deviceId);

        if (!$device || !$device->verifySecret($deviceSecret)) {
            return response()->json(['message' => 'Устройство не является доверенным'], 403);
        }

        $user = $device->user;

        // Check if account is blocked or deleted
        if ($user->trashed()) {
            return response()->json([
                'message' => 'Ваша учетная запись удалена. Обратитесь к администратору для восстановления.',
                'error' => 'account_deleted',
            ], 403);
        }
        if ($user->isBlocked()) {
            return response()->json([
                'message' => 'Ваша учетная запись заблокирована.' . ($user->blocked_reason ? ' Причина: ' . $user->blocked_reason : ''),
                'error' => 'account_blocked',
            ], 403);
        }

        // Проверка блокировки PIN
        if ($user->isPinLocked()) {
            $minutes = now()->diffInMinutes($user->pin_locked_until);
            return response()->json([
                'message' => "PIN-вход заблокирован. Попробуйте через {$minutes} мин.",
                'locked_until' => $user->pin_locked_until->toIso8601String(),
            ], 429);
        }

        // Rate limiting: 5 попыток за 5 минут на device_id + ip
        $rateLimitKey = "pin-login:{$deviceId}:{$request->ip()}";
        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            return response()->json([
                'message' => "Слишком много попыток. Повторите через {$seconds} сек.",
            ], 429);
        }

        if (!$user->pin_enabled) {
            return response()->json(['message' => 'PIN-вход не включён'], 403);
        }

        // Проверка PIN
        if (!$user->verifyPin($request->input('pin'))) {
            RateLimiter::hit($rateLimitKey, 300); // 5 минут
            $user->recordFailedPinAttempt();

            // Если слишком много попыток — отзываем устройство
            if ($user->pin_attempts >= 10) {
                $device->revoke();
                $this->audit->trustedDeviceRevoked($user->id, $device->id, $request);
                $this->audit->pinLoginFailed($user->id, $request, ['reason' => 'device_auto_revoked_after_max_attempts']);
                return response()->json([
                    'message'        => 'Устройство отозвано из-за множества неудачных попыток. Войдите по паролю.',
                    'device_revoked' => true,
                ], 403);
            }

            $remaining = max(0, 5 - $user->pin_attempts);
            $this->audit->pinLoginFailed($user->id, $request, ['attempts_remaining' => $remaining]);
            return response()->json([
                'message'            => 'Неверный PIN-код',
                'attempts_remaining' => $remaining,
            ], 401);
        }

        // Успешный вход по PIN
        RateLimiter::clear($rateLimitKey);
        $user->resetPinAttempts();

        // Обновить last_used_at и ip
        $device->update([
            'last_used_at' => now(),
            'ip_last'      => $request->ip(),
        ]);

        // Создать сессию
        Auth::login($user);
        $request->session()->regenerate();

        // Single-session: инвалидировать все сеансы кроме текущего
        $this->enforceSingleSession($user, $request->session()->getId());

        $this->audit->pinLoginSuccess($user->id, $request);

        return response()->json($user);
    }

    /**
     * POST /api/auth/pin/set
     *
     * Установить или изменить PIN.
     * Требует действительный step_up_token с scope=set_quick_pin.
     * Пользователи с паролем получают токен через /security/step-up/verify-password.
     * Пользователи без пароля — через /security/step-up/verify-phone-otp.
     */
    public function set(Request $request): JsonResponse
    {
        $request->validate([
            'pin'           => 'required|string|size:4|regex:/^\d{4}$/',
            'pin_confirm'   => 'required|string|same:pin',
            'step_up_token' => 'required|string',
            'trust_device'  => 'boolean',
        ]);

        $user = $request->user();

        // Verify step-up token
        try {
            $challenge = $this->stepUpService->validateToken(
                $request->input('step_up_token'),
                $user,
                'set_quick_pin',
            );
        } catch (StepUpTokenInvalidException $e) {
            $this->audit->stepUpRequiredActionBlocked($user->id, $request, [
                'action' => 'set_quick_pin',
                'reason' => 'invalid_step_up_token',
            ]);
            return response()->json(['message' => $e->getMessage(), 'error' => 'step_up_required'], 401);
        }

        $isNewPin = !$user->pin_enabled;

        // Установить PIN
        $user->setPin($request->input('pin'));

        // Consume token so it cannot be reused
        $this->stepUpService->consumeToken($challenge);

        if ($isNewPin) {
            $this->audit->methodQuickPinEnabled($user->id, $request, [
                'step_up_method' => $challenge->completed_method,
            ]);
        } else {
            $this->audit->methodQuickPinEnabled($user->id, $request, [
                'action'         => 'pin_changed',
                'step_up_method' => $challenge->completed_method,
            ]);
        }

        $response = [
            'message'     => 'PIN-код установлен',
            'pin_enabled' => true,
        ];

        // Доверить устройство если запрошено
        if ($request->boolean('trust_device', true)) {
            $cookieData = $this->issueTrustedDeviceCookies($user, $request);
            $response['device_trusted'] = true;

            return response()->json($response)
                ->withCookie($cookieData['tdid_cookie'])
                ->withCookie($cookieData['tds_cookie']);
        }

        return response()->json($response);
    }

    /**
     * POST /api/auth/pin/disable
     *
     * Отключить PIN.
     * Требует действительный step_up_token с scope=set_quick_pin.
     */
    public function disable(Request $request): JsonResponse
    {
        $request->validate([
            'step_up_token' => 'required|string',
        ]);

        $user = $request->user();

        try {
            $challenge = $this->stepUpService->validateToken(
                $request->input('step_up_token'),
                $user,
                'set_quick_pin',
            );
        } catch (StepUpTokenInvalidException $e) {
            $this->audit->stepUpRequiredActionBlocked($user->id, $request, [
                'action' => 'disable_quick_pin',
                'reason' => 'invalid_step_up_token',
            ]);
            return response()->json(['message' => $e->getMessage(), 'error' => 'step_up_required'], 401);
        }

        $user->disablePin();

        // Отозвать все доверенные устройства
        $user->activeTrustedDevices()->update(['revoked_at' => now()]);

        $this->stepUpService->consumeToken($challenge);

        $this->audit->methodQuickPinDisabled($user->id, $request, [
            'step_up_method' => $challenge->completed_method,
        ]);

        return response()->json(['message' => 'PIN-код отключён', 'pin_enabled' => false]);
    }

    /**
     * GET /api/auth/trusted-devices
     *
     * Список доверенных устройств текущего пользователя.
     */
    public function trustedDevices(Request $request): JsonResponse
    {
        $devices = $request->user()
            ->activeTrustedDevices()
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn (TrustedDevice $d) => [
                'id' => $d->id,
                'device_label' => $d->device_label,
                'ip_last' => $d->ip_last,
                'last_used_at' => $d->last_used_at?->toIso8601String(),
                'created_at' => $d->created_at?->toIso8601String(),
                'is_current' => $d->device_id === $request->cookie('tdid'),
            ]);

        return response()->json($devices);
    }

    /**
     * POST /api/auth/trusted-devices/{id}/revoke
     *
     * Отозвать доверенное устройство.
     */
    public function revokeDevice(Request $request, int $id): JsonResponse
    {
        $device = $request->user()
            ->activeTrustedDevices()
            ->findOrFail($id);

        $device->revoke();

        $this->audit->trustedDeviceRevoked($request->user()->id, $device->id, $request);

        return response()->json(['message' => 'Устройство отозвано']);
    }

    /**
     * POST /api/auth/trusted-device/forget
     *
     * «Сменить аккаунт» — удалить метку доверенного устройства в браузере + отозвать.
     */
    public function forgetDevice(Request $request): JsonResponse
    {
        $deviceId = $request->cookie('tdid');

        if ($deviceId) {
            $device = TrustedDevice::findActiveByDeviceId($deviceId);
            if ($device) {
                $device->revoke();
            }
        }

        // Delete cookies using parameters that EXACTLY match issuance:
        // same path '/', domain null, Secure flag, HttpOnly, SameSite=Lax.
        // Using cookie()->forget() is insufficient because it does not propagate
        // the Secure flag, which means browsers that enforce secure-cookie deletion
        // (Chrome 80+) will ignore the deletion header in production (HTTPS).
        $secure = !app()->environment('local', 'testing');

        return response()->json(['message' => 'Устройство забыто'])
            ->withCookie(cookie('tdid', '', -60, '/', null, $secure, true, false, 'Lax'))
            ->withCookie(cookie('tds',  '', -60, '/', null, $secure, true, false, 'Lax'));
    }

    /**
     * POST /api/auth/pin/trust-device
     *
     * Доверить текущее устройство для уже настроенного PIN.
     */
    public function trustDevice(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user->pin_enabled) {
            return response()->json([
                'message' => 'PIN-вход не включён для аккаунта.',
            ], 422);
        }

        $cookieData = $this->issueTrustedDeviceCookies($user, $request);

        return response()->json([
            'message' => 'Устройство добавлено в доверенные.',
            'device_trusted' => true,
        ])
            ->withCookie($cookieData['tdid_cookie'])
            ->withCookie($cookieData['tds_cookie']);
    }

    /**
     * POST /api/auth/terminate-sessions
     *
     * Завершить все сеансы (кроме текущего).
     */
    public function terminateSessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentSessionId = $request->session()->getId();

        // Удалить все сессии кроме текущей
        DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $currentSessionId)
            ->delete();

        $user->update(['current_session_id' => $currentSessionId]);

        return response()->json(['message' => 'Все другие сеансы завершены']);
    }

    /**
     * GET /api/auth/sessions
     *
     * Список активных сессий пользователя.
     * current — сессия текущего запроса, others — остальные.
     */
    public function sessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentSessionId = $request->session()->getId();

        $rows = DB::table('sessions')
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->get();

        $mapSession = function ($row) use ($currentSessionId) {
            $ua = $row->user_agent ?? '';
            $parsed = $this->parseUserAgent($ua);

            return [
                'id'             => $row->id,
                'is_current'     => $row->id === $currentSessionId,
                'platform'       => $parsed['platform'],
                'client'         => $parsed['client'],
                'device_name'    => $parsed['device_name'],
                'browser'        => $parsed['browser'],
                'ip_address'     => $row->ip_address,
                'last_active_at' => $row->last_activity
                    ? date('c', $row->last_activity)
                    : null,
                'city'           => null, // geo не реализован
                'country'        => null,
            ];
        };

        $current = null;
        $others = [];

        foreach ($rows as $row) {
            $mapped = $mapSession($row);
            if ($row->id === $currentSessionId) {
                $current = $mapped;
            } else {
                $others[] = $mapped;
            }
        }

        // Если текущая сессия не найдена в БД (race condition) — сконструировать из запроса
        if (!$current) {
            $ua = $request->userAgent() ?? '';
            $parsed = $this->parseUserAgent($ua);
            $current = [
                'id'             => $currentSessionId,
                'is_current'     => true,
                'platform'       => $parsed['platform'],
                'client'         => $parsed['client'],
                'device_name'    => $parsed['device_name'],
                'browser'        => $parsed['browser'],
                'ip_address'     => $request->ip(),
                'last_active_at' => now()->toIso8601String(),
                'city'           => null,
                'country'        => null,
            ];
        }

        return response()->json([
            'current' => $current,
            'others'  => $others,
        ]);
    }

    /**
     * POST /api/auth/sessions/terminate-others
     *
     * Завершить все сеансы кроме текущего (дублирует terminate-sessions для нового URL).
     */
    public function terminateOtherSessions(Request $request): JsonResponse
    {
        return $this->terminateSessions($request);
    }

    /**
     * Парсит User-Agent и возвращает platform / client / device_name / browser.
     */
    private function parseUserAgent(string $ua): array
    {
        // Определяем платформу
        $platform = 'unknown';
        if (preg_match('/Windows/i', $ua))       $platform = 'windows';
        elseif (preg_match('/Macintosh/i', $ua))  $platform = 'mac';
        elseif (preg_match('/Android/i', $ua))    $platform = 'android';
        elseif (preg_match('/iPhone|iPad/i', $ua)) $platform = 'ios';
        elseif (preg_match('/Linux/i', $ua))       $platform = 'linux';

        // Определяем браузер
        $browser = 'Unknown';
        if (preg_match('/Edg(e|\/)/i', $ua))         $browser = 'Edge';
        elseif (preg_match('/OPR|Opera/i', $ua))      $browser = 'Opera';
        elseif (preg_match('/YaBrowser/i', $ua))       $browser = 'Yandex';
        elseif (preg_match('/Chrome/i', $ua))          $browser = 'Chrome';
        elseif (preg_match('/Firefox/i', $ua))         $browser = 'Firefox';
        elseif (preg_match('/Safari/i', $ua))          $browser = 'Safari';

        // Клиент
        $client = 'web';

        // Имя устройства
        $platformNames = [
            'windows' => 'Windows',
            'mac'     => 'macOS',
            'android' => 'Android',
            'ios'     => 'iOS',
            'linux'   => 'Linux',
            'unknown' => 'Unknown',
        ];
        $device_name = $platformNames[$platform] ?? 'Unknown';

        return [
            'platform'    => $platform,
            'client'      => $client,
            'device_name' => $device_name,
            'browser'     => $browser,
        ];
    }

    /**
     * Доверить текущее устройство и вернуть данные для cookies.
     */
    private function issueTrustedDeviceCookies(User $user, Request $request): array
    {
        // Отозвать существующее устройство с тем же device_id (если есть)
        $existingDeviceId = $request->cookie('tdid');
        if ($existingDeviceId) {
            TrustedDevice::where('device_id', $existingDeviceId)->update(['revoked_at' => now()]);
        }

        $result = TrustedDevice::createForUser(
            $user,
            $request->userAgent() ?? 'Unknown',
            $request->ip()
        );

        $cookieLifetime = 60 * 24 * 180; // 180 days in minutes
        // Secure flag: true in production (HTTPS), false in local/testing so HTTP dev works.
        // Both cookies are HttpOnly — tds (device secret) must never be readable by JS.
        $secure = !app()->environment('local', 'testing');

        return [
            'tdid_cookie' => cookie('tdid', $result['device_id'],     $cookieLifetime, '/', null, $secure, true, false, 'Lax'),
            'tds_cookie'  => cookie('tds',  $result['device_secret'], $cookieLifetime, '/', null, $secure, true, false, 'Lax'),
        ];
    }

    /**
     * Принудить single-session: инвалидировать все сеансы кроме текущего.
     */
    private function enforceSingleSession(User $user, string $currentSessionId): void
    {
        // Удалить все sessions кроме текущей
        DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $currentSessionId)
            ->delete();

        $user->update([
            'current_session_id' => $currentSessionId,
            'last_login_at' => now(),
        ]);
    }
}
