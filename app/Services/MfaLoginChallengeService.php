<?php

namespace App\Services;

use Ahc\Jwt\JWT as AhcJwt;
use Ahc\Jwt\JWTException;
use App\Models\MfaLoginChallenge;
use App\Models\User;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

class MfaLoginChallengeService
{
    public const PURPOSE = 'api_login';

    public function issue(User $user): string
    {
        $jwt = $this->jwt();
        $now = now()->startOfSecond();
        $id = (string) Str::uuid();
        $expiresAt = $now->copy()->addSeconds($this->lifetime());

        $token = $jwt->encode([
            'jti' => $id,
            'uid' => $user->id,
            'purpose' => self::PURPOSE,
            'iat' => $now->getTimestamp(),
            'exp' => $expiresAt->getTimestamp(),
        ]);

        MfaLoginChallenge::query()->create([
            'id' => $id,
            'user_id' => $user->id,
            'purpose' => self::PURPOSE,
            'expires_at' => $expiresAt,
        ]);

        return $token;
    }

    public function resolve(string $token): ?MfaLoginChallenge
    {
        $jwt = $this->jwt();
        $segments = explode('.', $token);

        if (count($segments) !== 3) {
            return null;
        }

        try {
            $header = json_decode($this->decodeSegment($segments[0]), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException|RuntimeException) {
            return null;
        }

        if (! is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            return null;
        }

        try {
            $claims = $jwt->decode($token);
        } catch (JWTException) {
            return null;
        }

        if (! is_string($claims['jti'] ?? null)
            || ! is_string($claims['uid'] ?? null)
            || ($claims['purpose'] ?? null) !== self::PURPOSE
            || ! is_int($claims['exp'] ?? null)
            || ! is_int($claims['iat'] ?? null)
            || $claims['iat'] > now()->getTimestamp()
            || $claims['exp'] <= $claims['iat']
            || $claims['exp'] <= now()->getTimestamp()) {
            return null;
        }

        $challenge = MfaLoginChallenge::query()
            ->whereKey($claims['jti'])
            ->where('user_id', $claims['uid'])
            ->where('purpose', self::PURPOSE)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $challenge instanceof MfaLoginChallenge
            || $challenge->expires_at->getTimestamp() !== $claims['exp']) {
            return null;
        }

        return $challenge;
    }

    private function jwt(): AhcJwt
    {
        $configuredKey = config('api.mfa_login_challenge_key');

        if (! is_string($configuredKey) || $configuredKey === '') {
            throw new MfaLoginChallengeSigningConfigurationException('MFA login challenge signing key is not configured.');
        }

        $encodedKey = str_starts_with($configuredKey, 'base64:') ? substr($configuredKey, 7) : $configuredKey;
        $key = base64_decode($encodedKey, true);

        if (! is_string($key) || strlen($key) < 32) {
            throw new MfaLoginChallengeSigningConfigurationException('MFA login challenge signing key is invalid.');
        }

        $appKey = config('app.key');
        if (is_string($appKey)) {
            $encodedAppKey = str_starts_with($appKey, 'base64:') ? substr($appKey, 7) : $appKey;
            $decodedAppKey = base64_decode($encodedAppKey, true);

            if ($appKey === $configuredKey
                || hash_equals($appKey, $key)
                || (is_string($decodedAppKey) && hash_equals($decodedAppKey, $key))) {
                throw new MfaLoginChallengeSigningConfigurationException('MFA login challenge signing key must be independent from APP_KEY.');
            }
        }

        $lifetime = $this->lifetime();

        return (new AhcJwt($key, 'HS256', $lifetime))->setTestTimestamp(now()->getTimestamp());
    }

    private function lifetime(): int
    {
        $lifetime = config('api.mfa_login_challenge_lifetime');

        if (! is_int($lifetime) || $lifetime < 1) {
            throw new RuntimeException('MFA login challenge lifetime is invalid.');
        }

        return $lifetime;
    }

    private function decodeSegment(string $segment): string
    {
        if ($segment === '' || preg_match('/^[A-Za-z0-9_-]+$/', $segment) !== 1) {
            throw new RuntimeException('Invalid token segment.');
        }

        $decoded = base64_decode(strtr($segment, '-_', '+/').str_repeat('=', (4 - strlen($segment) % 4) % 4), true);

        if (! is_string($decoded)) {
            throw new RuntimeException('Invalid token segment.');
        }

        return $decoded;
    }
}
