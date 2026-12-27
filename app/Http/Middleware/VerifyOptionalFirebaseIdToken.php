<?php

namespace App\Http\Middleware;

use App\Exceptions\FirebaseAuthenticationException;
use App\Services\FirebaseTokenVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyOptionalFirebaseIdToken
{
    public function __construct(private readonly FirebaseTokenVerifier $verifier)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        if (! is_string($token) || trim($token) === '') {
            return $next($request);
        }

        try {
            $claims = $this->verifier->verify($token);
        } catch (FirebaseAuthenticationException $e) {
            $headers = $e->statusCode() === 401 ? ['WWW-Authenticate' => 'Bearer'] : [];

            return response()->json([
                'message' => $e->getMessage(),
            ], $e->statusCode(), $headers);
        }

        $email = isset($claims['email']) && is_string($claims['email'])
            ? strtolower(trim($claims['email']))
            : null;
        $name = isset($claims['name']) && is_string($claims['name'])
            ? trim($claims['name'])
            : null;

        $request->attributes->set('firebase_uid', (string) $claims['sub']);
        $request->attributes->set('firebase_email', $email !== '' ? $email : null);
        $request->attributes->set('firebase_name', $name !== '' ? $name : null);
        $request->attributes->set('firebase_claims', $claims);

        return $next($request);
    }
}
