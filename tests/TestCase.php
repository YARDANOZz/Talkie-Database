<?php

namespace Tests;

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected const FIREBASE_PROJECT_ID = 'talkie-9fdb2';

    protected const FIREBASE_TEST_KID = 'talkie-test-key-1';

    private const FIREBASE_JWKS_URL = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';

    private const FIREBASE_TEST_JWK_N = 'sDK1RCKKxbRfCUzvCqR8QvQEwAQLgQJetdcpIorsEeQfF5sxw-DxhVD3R2vPrFw0o7eDRgoXadxmsf2ci2pRp8gd2FjhsbDxNNIDU64xKuHBmoR70mXyA-eyHAbjLOrY4s8wLilKjnEkUwZWKxKy1l8vHzBjfJ8-_XRPC7PxbCVzabHBHPs-rvTb5QEzjBGW5ywCqyRTuxh3oBDg1M2sLowP-SEaJq7sV5FjLAQYMbOk5o-0AKy5h5ECdDWIMn7dvJ65h134hBwk4SE1vlLkhFQhQRo69oX-6eZp5szGlLFfutHcBMKqcDTe6vJPf7zpw_FbzZehRKGMGCx_6CFJ9w';

    private const FIREBASE_TEST_JWK_E = 'AQAB';

    private const FIREBASE_TEST_PRIVATE_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvAIBADANBgkqhkiG9w0BAQEFAASCBKYwggSiAgEAAoIBAQCwMrVEIorFtF8J
TO8KpHxC9ATABAuBAl611ykiiuwR5B8XmzHD4PGFUPdHa8+sXDSjt4NGChdp3Gax
/ZyLalGnyB3YWOGxsPE00gNTrjEq4cGahHvSZfID57IcBuMs6tjizzAuKUqOcSRT
BlYrErLWXy8fMGN8nz79dE8Ls/FsJXNpscEc+z6u9NvlATOMEZbnLAKrJFO7GHeg
EODUzawujA/5IRomruxXkWMsBBgxs6Tmj7QArLmHkQJ0NYgyft28nrmHXfiEHCTh
ITW+UuSEVCFBGjr2hf7p5mnmzMaUsV+60dwEwqpwNN7q8k9/vOnD8VvNl6FEoYwY
LH/oIUn3AgMBAAECggEABBzhfR/lhZenp06hAoEOhQPr+d/ply8WY88MJmhDve8r
PPriDawYRjS6rSg6fvz/DvhudccC/wRMBZvSeLD6R6v4garHGtS23ZcBX3aNzKpU
X6Kdc6c5iTUX6XXrdfPj/6wJ8LFuwSYTLqIe4QaCl84uZHX7Ze1qnITh6ZWMoe2w
jft+im0GGtX//8acvqfIatlKMGRx6zBdkv7aSkmBM91v6R/9COIJYKXU3eamekV6
oe9UrMXmMhk8GLMtqDkergNCm48Mq2ihyCV/CANzUAJKufQVCyt3HGh0m2hFJVxA
xmU3Mm3V9LCBa2CDGVk3/2jNh3KmOBpVk/Gjlb3Z8QKBgQC4NvVAxzdaRa8LWzKc
KECYwwlfobMgvOZjfhXp+ubHNDhyQyQ28fquo2cfWzrn2nhz216xlfKJBV9+rMx2
lRbTT0gGL/GuJJDZwgIsQsxINvY9ZrfxuYtsa/mApxhUOEBrbmNBGDahg+6VTMFE
tHpiT+4aSCJ2Bj+5sUMGy3yIKwKBgQD03AXyk6hb0kABOWsAlgfDAvOMGEJoi74R
mfwMaliUB175XJ9N9vEDUD6Grjxlt7BXCm4EqeNVEbHEgOlpo/1rD98IbsprO/KI
ojmJW5wu2ZcT/Os0g5enPotYjAuIFFjGVlYpgNHmwWp0mKas9zqB6gtyThXlgHrR
1/PPLB0zZQKBgF27wTFT7OtnF7l8jxT8OlpAq41Ylu/qjoRDjN0AyNrFzI7/cPbw
S7D+/iLrZd7BwJabIeTUupNUA5JOVL9l/zZIWgqj7KLCgl37JOXmm1GHfeYiVSiP
U804Z705yNxZvxWrFp/xtSKcIhMf+ht+heNubmY7HCXX6icPdl6Hvfb/AoGAUMi+
lZettg2Z3E2LRfg5u1cf7xqZ3lAsdzYseBQmAUClTvQGAvzz6znwRxL5Dj4aSb1B
Kvy56fkag1BcsePO2iG0Xd3fnp16mSWcgfrdfn9/XrLVDtBTmnQCGUarD0xXNaiK
aMr9dXpemvU6GFrAzNfgyueEReGro8vxvmo5gBkCgYB+5oBgXB7ow07884ds4uUt
8cvB/odzMwOJVOddZis4AAd2zmAWo4arjooBor/TF0vnz32JkfsrosYSBNG5BaNr
q5WTXahXhphBy0AAoV2rck2wlWJXTi17CLl1ypVIGJoK8QWXkJtu/ZPQeK0k6o8p
JwL5fNH3gDXoODKmOZp5tw==
-----END PRIVATE KEY-----
PEM;

    private const FIREBASE_ALTERNATIVE_PRIVATE_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvAIBADANBgkqhkiG9w0BAQEFAASCBKYwggSiAgEAAoIBAQCtfE2SMODlWN+G
djUFyU5DYTkbqnYgxdWb4B/PLKOBIU03tG/e4wnv4Qmxk071ubGl8NpP/LYB01mr
41vSJHNa9MTK3c8hd6nVr25RzywbbKCg1fwl3eH1lJTZ4fxKMqsjk6xqL21OaDqD
lGTikeebu3nzxzybQscaPmmeoUOkWKGs+34IRZvYVUhtpIUY4vFIwTHiVNK4oL7/
75PMpb2jSP5siIfxZP1ncDXEizP6VyNwLHkt+IgxdI1dZWhJ1C+JjMJq7k6ely/+
rthBtcuyuKNtmFe1jHrC6rrUi5jPvWgDiqDlmhULFR3eeuCdaC6IgNYjpxyRJI2M
zj5NE5P5AgMBAAECggEAEIh8cAaJIvJG+G6C0Rav3GCt65gMLUVip7ntQ3YymCzP
ShQVET272wjW6VMWPvlqbQZjbSSynRaXliJTGYIbHZD0FuKanyA4puz9a33TQJh9
RQv/krBER34tzVyUXuct7h8LBbeYCCqLYQd0XIShI53zRQCOIxHIcxTS8KjXucKx
oDsBoE0a2vnw7OwOQXyuhelDPvV+d2ck9rYJ+Y85UvLBdh+s0fPyxnuFIHcZbPaP
XbzunEnZ20aIflan1pQ1xdpeOodM5satq5nwomGxEFu94oHwmnQ5lPXIvmiWSEPX
Kp84MCO4sJ49HZa3hvfHRZ1mmpEfcHA8veleNiyiPQKBgQDCLOZH7LGgX1uZODMM
37of36hamspzrYFFW7t0plJDwc99Dl8DJBoWxNoHzk4d5fULuu3BCSX3ifaB338h
gT7KFLjbQQbni9AJF/7Ekr31ngBDSnViLaZUnCMmi1n7vGwWfHDhQlgOREaBFlAA
KfNCELjnqSCbe3Vne6sDVWhCJwKBgQDkuP1nKIObnGlMxhsWCKU3qn76RkRRewKM
tPs+HMgCzWaUSDbQodA4Va4lfdUr4gXM7tJN6A8LWtB7aLrO0IGLIsNeHcbolHgG
qLqyZ58JffWIsSCsQTb2iu03/9oaMRx3ekvfHaOueT8KeVcHuxeK0T6qgeoemAbl
w4BE3Urs3wKBgGLU0Zz4N2ymPIwfE7TQxv5kK196e+MnA64Ww7Ha2fJM2lwPjYKe
xHykU0k304DaQ8Bls4/WJTH6UbLG3AFktF3M8E4Aqg/+lLOcN/s7qV4zvnSBmH+R
NqDIHAgJU5KS0/0Z96Zfy0vvqmcXwT5kG8Gbm1GmPseErjwusNtwhDFvAoGAa7/i
UOi7J2HGEY76T6T/AHxnmUvk/2Wty8+u1JIGf5t4Cb8DY8H3L7LdeXgQJr4x8VtI
477A555+vMSXzLpZbMyRsRLiE8ttx+VRHp7GQ1h9hUm8lKmcVQUZv9neS5x7RqXs
fE2gQJ+J3UtQfqna62Cr3vOY8ZS5GyDAmrCNjY0CgYB2qnUgSLql8uJlih5VwaPE
uga/gRnowjEsGb8vxfDN0NZg/feBjyrMlNlD0mBunqxfeZkggdPd//HPTYH9pY/T
ia3imoR8Ff+eW5Zy3Oxm5nmHAcOxmARw/yZwCFWlWovVaqHipLkQmR79bdnt4ReI
pYvnUWncU8QbVlo+mmxDMQ==
-----END PRIVATE KEY-----
PEM;

    /**
     * @var array{private: \OpenSSLAsymmetricKey, jwk: array<string, string>}|null
     */
    private static ?array $firebaseTestKey = null;

    private static ?\OpenSSLAsymmetricKey $alternativeSigningKey = null;

    protected bool $firebaseJwksAvailable = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.firebase.project_id' => self::FIREBASE_PROJECT_ID]);

        Http::fake(function ($request) {
            if ($request->url() === self::FIREBASE_JWKS_URL) {
                if (! $this->firebaseJwksAvailable) {
                    return Http::response('jwks unavailable', 500);
                }

                return Http::response(
                    ['keys' => [$this->firebaseTestJwk()]],
                    200,
                    ['Cache-Control' => 'public, max-age=3600']
                );
            }

            return Http::response([], 200);
        });
    }

    protected function withFirebaseToken(
        string $uid,
        ?string $email = null,
        array $claimOverrides = [],
        ?\OpenSSLAsymmetricKey $privateKey = null,
        string $kid = self::FIREBASE_TEST_KID,
    ): static {
        return $this->withToken($this->makeFirebaseIdToken($uid, $email, $claimOverrides, $privateKey, $kid));
    }

    protected function makeFirebaseIdToken(
        string $uid,
        ?string $email = null,
        array $claimOverrides = [],
        ?\OpenSSLAsymmetricKey $privateKey = null,
        string $kid = self::FIREBASE_TEST_KID,
    ): string {
        $now = time();

        $claims = [
            'iss' => 'https://securetoken.google.com/' . self::FIREBASE_PROJECT_ID,
            'aud' => self::FIREBASE_PROJECT_ID,
            'auth_time' => $now - 10,
            'user_id' => $uid,
            'sub' => $uid,
            'iat' => $now - 10,
            'exp' => $now + 3600,
            'email_verified' => true,
            'firebase' => [
                'identities' => ['email' => $email !== null ? [$email] : []],
                'sign_in_provider' => 'password',
            ],
        ];

        if ($email !== null) {
            $claims['email'] = $email;
        }

        $claims = array_merge($claims, $claimOverrides);

        return JWT::encode(
            $claims,
            $privateKey ?? $this->firebaseTestKey()['private'],
            'RS256',
            $kid
        );
    }

    protected function alternativeSigningKey(): \OpenSSLAsymmetricKey
    {
        if (self::$alternativeSigningKey !== null) {
            return self::$alternativeSigningKey;
        }

        $resource = openssl_pkey_get_private(self::FIREBASE_ALTERNATIVE_PRIVATE_KEY);
        if ($resource === false) {
            throw new RuntimeException('Unable to load alternative RSA test key.');
        }

        self::$alternativeSigningKey = $resource;

        return $resource;
    }

    /**
     * @return array<string, string>
     */
    protected function firebaseTestJwk(): array
    {
        return $this->firebaseTestKey()['jwk'];
    }

    /**
     * @return array{private: \OpenSSLAsymmetricKey, jwk: array<string, string>}
     */
    private function firebaseTestKey(): array
    {
        if (self::$firebaseTestKey !== null) {
            return self::$firebaseTestKey;
        }

        $resource = openssl_pkey_get_private(self::FIREBASE_TEST_PRIVATE_KEY);
        if ($resource === false) {
            throw new RuntimeException('Unable to load RSA test key.');
        }

        self::$firebaseTestKey = [
            'private' => $resource,
            'jwk' => [
                'kty' => 'RSA',
                'alg' => 'RS256',
                'use' => 'sig',
                'kid' => self::FIREBASE_TEST_KID,
                'n' => self::FIREBASE_TEST_JWK_N,
                'e' => self::FIREBASE_TEST_JWK_E,
            ],
        ];

        return self::$firebaseTestKey;
    }
}
