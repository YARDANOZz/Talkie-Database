<?php

namespace App\Services;

use App\Exceptions\FirebaseAuthenticationException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class FirebaseTokenVerifier
{
    private const JWKS_URL = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';

    private const CLOCK_SKEW_SECONDS = 60;

    private const DEFAULT_JWKS_TTL_SECONDS = 3600;

    /**
     * @return array<string, mixed>
     */
    public function verify(string $idToken): array
    {
        $projectId = trim((string) config('services.firebase.project_id', ''));
        if ($projectId === '') {
            throw new FirebaseAuthenticationException('Firebase authentication is not configured.', 503);
        }

        $header = $this->decodeHeader($idToken);
        $key = $this->resolvePublicKey((string) $header['kid'], $projectId);

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::CLOCK_SKEW_SECONDS;

        try {
            $claims = (array) JWT::decode($idToken, $key);
        } catch (Throwable) {
            throw $this->invalidTokenException();
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        $this->assertClaims($claims, $projectId);

        return $claims;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeHeader(string $idToken): array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw $this->invalidTokenException();
        }

        try {
            $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw $this->invalidTokenException();
        }

        if (! is_array($header)
            || ($header['alg'] ?? null) !== 'RS256'
            || empty($header['kid'])
            || ! is_string($header['kid'])) {
            throw $this->invalidTokenException();
        }

        return $header;
    }

    private function resolvePublicKey(string $kid, string $projectId): \Firebase\JWT\Key
    {
        $keys = $this->parseKeys($this->fetchJwks($projectId, false));
        if (! isset($keys[$kid])) {
            $keys = $this->parseKeys($this->fetchJwks($projectId, true));
        }

        if (! isset($keys[$kid])) {
            throw $this->invalidTokenException();
        }

        return $keys[$kid];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchJwks(string $projectId, bool $forceRefresh): array
    {
        $cacheKey = 'firebase_id_token_jwks_' . md5($projectId);

        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        }

        try {
            $response = Http::acceptJson()->timeout(6)->get(self::JWKS_URL);
        } catch (Throwable) {
            throw new FirebaseAuthenticationException('Unable to verify Firebase ID token at this time.', 503);
        }

        $keys = $response->successful() ? $response->json('keys') : null;
        if (! is_array($keys) || $keys === []) {
            throw new FirebaseAuthenticationException('Unable to verify Firebase ID token at this time.', 503);
        }

        Cache::put(
            $cacheKey,
            $keys,
            now()->addSeconds($this->resolveCacheTtl($response->header('Cache-Control')))
        );

        return $keys;
    }

    /**
     * @param array<int, mixed> $jwks
     * @return array<string, \Firebase\JWT\Key>
     */
    private function parseKeys(array $jwks): array
    {
        try {
            return JWK::parseKeySet(['keys' => $jwks], 'RS256');
        } catch (Throwable) {
            throw new FirebaseAuthenticationException('Unable to verify Firebase ID token at this time.', 503);
        }
    }

    private function resolveCacheTtl(?string $cacheControl): int
    {
        if (is_string($cacheControl) && preg_match('/max-age=(\d+)/i', $cacheControl, $matches) === 1) {
            return max(300, min((int) $matches[1], 86400));
        }

        return self::DEFAULT_JWKS_TTL_SECONDS;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function assertClaims(array $claims, string $projectId): void
    {
        $now = time();
        $leeway = self::CLOCK_SKEW_SECONDS;

        $sub = $claims['sub'] ?? null;
        if (! is_string($sub) || trim($sub) === '' || strlen($sub) > 128) {
            throw $this->invalidTokenException();
        }

        if (($claims['aud'] ?? null) !== $projectId) {
            throw $this->invalidTokenException();
        }

        if (($claims['iss'] ?? null) !== "https://securetoken.google.com/{$projectId}") {
            throw $this->invalidTokenException();
        }

        $exp = $claims['exp'] ?? null;
        if (! is_numeric($exp) || $now - $leeway >= (int) $exp) {
            throw $this->invalidTokenException();
        }

        $iat = $claims['iat'] ?? null;
        if (! is_numeric($iat) || (int) $iat > $now + $leeway) {
            throw $this->invalidTokenException();
        }

        $authTime = $claims['auth_time'] ?? null;
        if (! is_numeric($authTime) || (int) $authTime > $now + $leeway) {
            throw $this->invalidTokenException();
        }

        if (isset($claims['email']) && ! is_string($claims['email'])) {
            throw $this->invalidTokenException();
        }
    }

    private function invalidTokenException(): FirebaseAuthenticationException
    {
        return new FirebaseAuthenticationException('Invalid or expired Firebase ID token.', 401);
    }
}
