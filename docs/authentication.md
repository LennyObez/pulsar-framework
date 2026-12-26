# Authentication

Pulsar provides a guard-based authentication system with lazy identity resolution, session and token guards, password hashing, and two-factor authentication (TOTP + recovery codes). All auth services are configured via the `auth` section of `config/security.php` and registered automatically in the Kernel boot pipeline.

## Architecture

### Hybrid identity resolution

Authentication uses a two-tier approach to avoid paying the cost of full authentication on every request:

1. **Global middleware** (`AuthenticationMiddleware`) runs on every request but only performs cheap work - creating a `SecurityContext` wrapper, publishing it into `AuthenticationState`, and setting a default `AnonymousIdentity` on the request attributes.
2. **Route-level middleware** (`AuthorizationMiddleware`, `TwoFactorMiddleware`) triggers full identity resolution via `SecurityContext::identity()` only on protected routes.

```
Request
  │
  ▼
AuthenticationMiddleware (global)
  │  Publishes the lazy SecurityContext into AuthenticationState
  │  Sets _security_context (the same instance)
  │  Sets _identity = AnonymousIdentity
  ▼
AuthorizationMiddleware (route-level, optional)
  │  Calls SecurityContext::identity() → triggers AuthManager::authenticate()
  │  Checks Gate permissions
  ▼
TwoFactorMiddleware (route-level, optional)
  │  Checks TwoFactorStatus
  ▼
Handler
```

Handlers on unprotected routes receive `AnonymousIdentity` by default. If they need the real identity (e.g., for personalization), they trigger lazy resolution explicitly:

```php
$context = $request->attribute('_security_context');
$identity = $context->identity(); // Resolves on first call, cached thereafter
```

## Configuration

### config/security.php

```php
return [
    // ... existing session, csrf, headers, rate_limit config ...

    'auth' => [
        'default_guard' => 'session',

        'guards' => [
            ['name' => 'session', 'driver' => 'session', 'enabled' => true],
            ['name' => 'token', 'driver' => 'token', 'enabled' => true],
        ],

        'two_factor' => [
            'enabled' => false,
            'issuer' => 'Pulsar',
            'code_digits' => 6,
            'code_period' => 30,
            'verification_window' => 1,
            'recovery_code_count' => 8,
        ],

        'authorization' => [
            'roles' => [
                'admin' => ['permissions' => ['*']],
                'editor' => ['permissions' => ['content.view', 'content.create', 'content.edit']],
                'viewer' => ['permissions' => ['content.view']],
            ],
            'super_roles' => ['admin'],
        ],
    ],
];
```

### Config DTOs

| Class                 | Responsibility                        |
| --------------------- | ------------------------------------- |
| `AuthConfig`          | Top-level; composes guard, 2FA, authz |
| `AuthGuardConfig`     | Guard name, driver, enabled flag      |
| `TwoFactorConfig`     | TOTP settings and recovery code count |
| `AuthorizationConfig` | Role definitions and super-role list  |

All DTOs are `readonly` classes with `fromArray()` factory methods.

## Identity

### IdentityInterface

The core contract for any authenticated (or anonymous) identity:

```php
interface IdentityInterface
{
    public function id(): string;
    public function displayName(): string;
    /** @return list<string> */
    public function roles(): array;
    public function hasRole(string $role): bool;
    public function twoFactorStatus(): TwoFactorStatus;
    public function isAuthenticated(): bool;
    /** @return array<string, mixed> */
    public function attributes(): array;
    public function attribute(string $key, mixed $default = null): mixed;
}
```

### Identity

Readonly value object implementing `IdentityInterface`. Supports session serialization and immutable 2FA status transitions:

```php
$identity = new Identity(
    id: 'user-42',
    displayName: 'Jane Doe',
    roles: ['admin'],
    twoFactorStatus: TwoFactorStatus::Disabled,
    attributes: ['email' => 'jane@example.com'],
);

// Serialize for session storage
$data = $identity->toArray();

// Reconstitute from session
$restored = Identity::fromArray($data);

// Immutable 2FA status update
$verified = $identity->withTwoFactorStatus(TwoFactorStatus::Verified);
```

### AnonymousIdentity

Null object pattern for unauthenticated requests:

- `id()` returns `''`
- `displayName()` returns `'Anonymous'`
- `isAuthenticated()` returns `false`
- `roles()` returns `[]`

### TwoFactorStatus

```php
enum TwoFactorStatus: string
{
    case Disabled = 'disabled';  // 2FA not enabled
    case Pending  = 'pending';   // Authenticated but awaiting 2FA code
    case Verified = 'verified';  // Full authentication including 2FA
}
```

## Guards

Guards extract identity from the request. Each guard returns `null` if it cannot authenticate, allowing the next guard to try.

### GuardInterface

```php
interface GuardInterface
{
    public function authenticate(Request $request): ?IdentityInterface;
    public function name(): string;
}
```

### SessionGuard

Session-based authentication using `SessionInterface` from the security subsystem.

```php
$guard = new SessionGuard($session);

// Login - stores identity and regenerates session ID (prevents fixation)
$guard->login($identity);

// Authenticate - reads identity from session
$resolved = $guard->authenticate($request); // ?IdentityInterface

// Update identity without session regeneration (e.g., after 2FA verification)
$guard->updateIdentity($verifiedIdentity);

// Logout - removes identity and regenerates session ID
$guard->logout();
```

Session key: `_pulsar_identity`

### TokenGuard

Bearer token authentication. Extracts the token from the `Authorization` header and delegates resolution to a `TokenResolverInterface`:

```php
// Request: Authorization: Bearer <token>
$guard = new TokenGuard($resolver);
$identity = $guard->authenticate($request);
```

### TokenResolverInterface

Applications implement this interface to integrate JWT, API keys, or custom token schemes:

```php
interface TokenResolverInterface
{
    public function resolve(string $token): ?IdentityInterface;
}
```

Register the implementation in the container. The Kernel creates `TokenGuard` only if `TokenResolverInterface` is bound:

```php
$container->instance(TokenResolverInterface::class, new JwtTokenResolver($secretKey));
```

### Custom guards

Implement `GuardInterface` and register with `AuthManager`:

```php
final readonly class ApiKeyGuard implements GuardInterface
{
    public function authenticate(Request $request): ?IdentityInterface
    {
        $key = $request->header('X-Api-Key');
        if ($key === null) {
            return null;
        }
        return $this->repository->findByApiKey($key);
    }

    public function name(): string
    {
        return 'api-key';
    }
}
```

## AuthManager

Orchestrates multiple guards in registration order, falling back to `AnonymousIdentity` if none can authenticate:

```php
$manager = new AuthManager(defaultGuardName: 'session');
$manager->addGuard($sessionGuard);
$manager->addGuard($tokenGuard);

// Tries session → token → returns AnonymousIdentity
$identity = $manager->authenticate($request);

// Access a specific guard
$sessionGuard = $manager->guard('session');
```

## SecurityContext

Lazy wrapper around `AuthManager`. Identity is resolved only on first access and cached:

```php
$context = new SecurityContext($authManager, $request);

// No authentication has happened yet

$identity = $context->identity();    // Triggers AuthManager::authenticate() once
$identity = $context->identity();    // Returns cached result
$context->isAuthenticated();         // Delegates to identity
```

## Password hashing

Argon2id password hashing via PHP's built-in functions. Defaults follow [OWASP 2024 recommendations](https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html) for Argon2id:

```php
$hasher = new PasswordHasher();

$hash = $hasher->hash('secret-password');
$valid = $hasher->verify('secret-password', $hash);  // true
$rehash = $hasher->needsRehash($hash);                // false (fresh hash)
```

### Recommended production parameters

The default parameters match OWASP 2024 recommendations and should be used unless you have specific benchmarking data for your hardware:

| Parameter    | Default | OWASP minimum | Description           |
| ------------ | ------- | ------------- | --------------------- |
| `memoryCost` | 19456   | 19456 (19 MB) | Memory usage in KiB   |
| `timeCost`   | 2       | 2             | Number of iterations  |
| `threads`    | 1       | 1             | Degree of parallelism |

The hasher enforces minimum floors to prevent insecure configurations:

- `memoryCost` must be at least 15360 KiB (15 MiB)
- `timeCost` must be at least 2

Attempting to construct a `PasswordHasher` with parameters below these floors throws `InvalidArgumentException`.

### Custom Argon2id parameters

If your hardware supports higher costs, increase memory first (most effective defense against GPU attacks), then iterations:

```php
$hasher = new PasswordHasher(
    memoryCost: 65536, // 64 MiB
    timeCost: 3,
    threads: 1,
);
```

### Test environments

Tests should use cheap parameters with the `allowWeakParameters` flag to avoid slow hashing:

```php
$hasher = new PasswordHasher(
    memoryCost: 256,
    timeCost: 1,
    threads: 1,
    allowWeakParameters: true,
);
```

The `allowWeakParameters` flag bypasses floor validation. Never use this in production code.

## Two-factor authentication

### Overview

Pulsar includes TOTP (RFC 6238) generation and verification with recovery codes as a fallback. The 2FA system is optional and controlled via config.

### Setup flow

Every write and verify method takes the identity id as its **first** argument -
replay prevention is scoped per identity, and a verifier that could not name the
identity could not scope anything. This changed in 1.0.0-rc.8; code written
against the older two-argument signatures does not compile.

```php
use Pulsar\Auth\TwoFactor\TwoFactorPurpose;
use Pulsar\Auth\TwoFactor\VerifyReason;

$manager = $container->get(TwoFactorManagerInterface::class);

// 1. Begin setup - generates secret, provisioning URI, and recovery codes
$setup = $manager->beginSetup($identity);
// Returns exactly these four keys:
// [
//     'secret' => '<raw binary>',
//     'secret_base32' => 'JBSWY3DPEHPK3PXP...',
//     'provisioning_uri' => 'otpauth://totp/Pulsar:user@example.com?...',
//     'recovery_codes' => ['A3F2-9B4C-7D1E-F056', ...],  // plaintext, shown once
// ]

// 2. Display QR code from provisioning_uri, show recovery codes to user.
//    Carry $setup['secret'] through this step - nothing has stored it yet.

// 3. Confirm setup - user enters code from authenticator app
$result = $manager->confirmSetup($identity->id(), $setup['secret'], $userCode);

if ($result->confirmed) {
    // The secret is now stored encrypted via TotpSecretStoreInterface.
    // Persist the recovery codes yourself - see "Recovery code storage".
} else {
    $result->reason; // VerifyReason::InvalidCode or VerifyReason::RateLimited
}
```

`confirmSetup()` returns a `Confirm2faSetupResult` (`confirmed`, `reason`), not a
boolean: a refusal caused by the rate limiter and a refusal caused by a wrong
code are different incidents and must not collapse into one `false`.

### Verification flow

```php
// During login, after password verification. The secret is loaded from
// TotpSecretStoreInterface - you do not pass it.
$result = $manager->verifyCode($identityId, $userCode, TwoFactorPurpose::Login);

$result->verified;          // bool
$result->reason;            // VerifyReason
$result->purpose;           // the TwoFactorPurpose that was checked
$result->acceptedTimeStep;  // ?int - the accepted step, null on failure

// Recovery code fallback:
$index = $manager->verifyRecoveryCode($identityId, $userCode);
// Returns matched index (0-based) or -1 if invalid
```

Two failure modes look like a wrong code and are not:

- `VerifyReason::NotEnrolled` - no `TotpSecretStoreInterface` is bound, or the
  store holds no secret for this identity. Nothing was checked.
- `VerifyReason::RateLimited` - returned both when the limiter refuses **and**
  when no `TwoFactorRateLimiterInterface` is bound at all. `verifyCode()` fails
  closed: an unwired limiter denies every attempt rather than allowing
  unlimited ones. Dev and test environments bind
  `AllowAllTwoFactorRateLimiter` explicitly so that the absence of rate
  limiting is a visible line of wiring.

`verifyCodeWithSecret()` takes an explicit secret instead of consulting the
store. It is deprecated and scheduled for removal in 2.0; new code uses
`verifyCode()`.

### Identity status transitions

After password authentication, if 2FA is enabled, the identity starts with `Pending` status:

```php
$identity = new Identity(
    id: 'user-1',
    displayName: 'User',
    roles: ['user'],
    twoFactorStatus: TwoFactorStatus::Pending,
);

// After TOTP verification, transition to Verified:
$verified = $identity->withTwoFactorStatus(TwoFactorStatus::Verified);

// Update the session guard with the verified identity:
$sessionGuard->updateIdentity($verified);
```

### TOTP internals

`TotpGenerator` implements RFC 6238 (TOTP) built on RFC 4226 (HOTP):

- Default: 6-digit codes, 30-second period, SHA-1 algorithm (uses PHP's `hash_hmac('sha1', ...)` per RFC 6238; this is an exception to the libsodium-only policy because TOTP mandates SHA-1 HMAC)
- `TotpVerifier` checks codes within a configurable time window (default ±1 period) to account for clock drift
- All comparisons use constant-time operations

### Recovery codes

- Generated in `XXXX-XXXX-XXXX-XXXX` format (8 random bytes = 16 hex chars, uppercase)
- Default: 8 codes per setup
- Verification is case-insensitive with constant-time comparison
- Each code is single-use - applications should mark used codes

## Middleware

### AuthenticationMiddleware (global)

Runs on every request. Builds the request's `SecurityContext`, publishes it into
`AuthenticationState`, and attaches it plus a default `AnonymousIdentity` to the request
attributes. Does **not** trigger full authentication:

```php
// Registered automatically as global middleware by Kernel
// Publishes: the SecurityContext, into AuthenticationState
// Sets: _security_context (the same instance), _identity and identity (AnonymousIdentity)
```

#### The identity attributes are an output, never an input

`_identity` and `identity` are written for the controllers and extensions that read them.
Nothing in the framework reads them back to decide who is calling. They used to be read back:
this middleware preserved an already-authenticated `identity` attribute in place of the
context it would otherwise build, so any frame piped ahead of it could name the caller — and
route model binding, which authorized against that attribute, believed it.

Anything that legitimately knows the caller before the guards do says so through
`AuthenticationState`, which needs the container and is therefore reachable only from the
composition root. `pulsar serve --dev-identity` is the one such caller in the framework: it
publishes a `SecurityContext::established()` before `Kernel::handle()` runs, and this
middleware leaves an already-established context alone.

`AuthenticationState` is registered for per-request reset, so a resident worker does not carry
one request's caller into the next.

### AuthorizationMiddleware (route-level)

Triggers lazy identity resolution and checks permissions via the Gate. Returns `401 Unauthorized` for anonymous users and `403 Forbidden` for insufficient permissions:

```php
// Apply via route middleware alias 'auth':
$route = new Route(
    methods: [Method::GET],
    path: '/admin/users',
    handler: $handler,
    attributes: ['permissions' => ['users.view']],
    middleware: ['auth'],
);
```

See [Authorization](authorization.md) for details on the Gate and permission model.

### TwoFactorMiddleware (route-level)

Blocks requests where `TwoFactorStatus` is `Pending`. Allows `Disabled` and `Verified`:

```php
// Apply via route middleware alias '2fa':
$route = new Route(
    methods: [Method::GET],
    path: '/dashboard',
    handler: $handler,
    middleware: ['2fa'],
);
```

### SensitiveOperationMiddleware (route-level)

Runs `AccountTakeoverGuard` over an operation before the handler can perform it. The route names the operation it performs in its attributes, the same way it names the permissions it requires:

```php
// Apply via route middleware alias 'sensitive':
$route = new Route(
    methods: [Method::POST],
    path: '/account/password',
    handler: $handler,
    attributes: ['sensitive_operation' => 'password_change'],
    middleware: ['auth', 'sensitive'],
);
```

Accepted values are the cases of `SensitiveOperation`: `password_change`, `email_change`, `mfa_disable`, `recovery_code_regenerate`, `account_delete`, `api_key_create`. The enum case itself may be passed instead of the string.

Two checks run, each with a different failure mode:

1. **Re-authentication window** (default 5 minutes). Changing a password from a session opened hours ago is the classic takeover: the attacker holds a stolen cookie, not the credentials. Either a fresh login or a completed step-up challenge satisfies the window, so a route already carrying `step-up` does not prompt twice.
2. **Takeover risk.** A credential change arriving from a different address _and_ a different device than the session was opened on is refused; one of the two passes but is recorded, because a mobile network re-issuing an address is ordinary and a swapped device is not.

Both outcomes are written to the HMAC-chained audit log against the authenticated identity — `auth.takeover.high_risk`, `auth.takeover.elevated_risk`, or `auth.sensitive_operation.refused` with the reason.

The middleware is fail-closed throughout. A route carrying the alias without a recognised `sensitive_operation`, a request with no security context, an unauthenticated identity, a session with no metadata to compare against, and an audit sink that cannot record the decision all produce `403 Forbidden` rather than a silent pass.

Behind a load balancer, bind a `TrustedProxy` so the guard compares the real client address: without one every request carries the balancer's `REMOTE_ADDR` and no address change is ever visible.

## Exceptions

### AuthenticationException

Factory methods for common authentication failures:

| Method                 | Message                                  |
| ---------------------- | ---------------------------------------- |
| `invalidCredentials()` | `'Invalid credentials.'`                 |
| `unknownGuard($name)`  | `'Unknown guard: {name}.'`               |
| `noGuardsConfigured()` | `'No authentication guards configured.'` |
| `sessionExpired()`     | `'Session has expired.'`                 |
| `tokenMissing()`       | `'Authentication token is missing.'`     |
| `tokenInvalid()`       | `'Authentication token is invalid.'`     |

### AuthorizationException

Factory methods for authorization failures:

| Method                    | Message                                 |
| ------------------------- | --------------------------------------- |
| `permissionDenied($perm)` | `'Permission denied: {permission}.'`    |
| `roleNotFound($role)`     | `'Role not found: {role}.'`             |
| `policyDenied($policy)`   | `'Access denied by policy: {policy}.'`  |
| `unauthenticated()`       | `'Authentication required.'`            |
| `twoFactorRequired()`     | `'Two-factor authentication required.'` |

## Kernel boot integration

Auth services are registered during `Kernel::boot()` after security services:

```
Boot → Config → Logger → Tracer → Metrics → ErrorTracker → ExceptionHandler
  → SecurityServices → AuthServices → DiagnosticsRoute → Extensions
```

The `createAuthServices()` method registers services conditionally based on config and container state:

| Service                                                 | Condition                                                                                 |
| ------------------------------------------------------- | ----------------------------------------------------------------------------------------- |
| `PasswordHasher`                                        | Always                                                                                    |
| `SessionGuard`                                          | `SessionInterface` bound in container                                                     |
| `TokenGuard`                                            | `TokenResolverInterface` bound in container                                               |
| `AuthManager`                                           | Always                                                                                    |
| `InMemoryRoleRegistry`                                  | Always (populated from config roles)                                                      |
| `Gate`                                                  | Always                                                                                    |
| `TwoFactorManager`                                      | `two_factor.enabled` is `true`                                                            |
| `AuthenticationMiddleware`                              | Always (registered as global middleware)                                                  |
| `AuthorizationMiddleware`                               | Always (alias: `'auth'`)                                                                  |
| `TwoFactorMiddleware`                                   | Always (alias: `'2fa'`)                                                                   |
| `StepUpMiddleware`                                      | `SessionInterface` bound (alias: `'step-up'`)                                             |
| `AccountTakeoverGuard` + `SensitiveOperationMiddleware` | `SessionInterface`, `SessionManager`, and a PSR-3 logger all bound (alias: `'sensitive'`) |

## Related docs

- [Authorization](authorization.md): Gate, permissions, and policy model
- [Security baseline](security-baseline.md): secure defaults and hardening checklist
- [Compliance](compliance.md): regulatory requirements and audit evidence

---

## Appendix: security threat model

Threat model, secure defaults, and deployment guidance for Pulsar's authentication subsystems: two-factor authentication (2FA), social single sign-on (SSO), session management, and step-up re-authentication.

### Authentication threats

| Threat                       | Attack vector                                                     | Mitigation                                                                                                                          |
| ---------------------------- | ----------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| Credential stuffing          | Automated login attempts using leaked credential lists            | Rate limiting via `TwoFactorRateLimiterInterface` with `ip`, `user_agent_hash`, `device_id` context keys; audit trail for detection |
| Brute force (TOTP)           | Exhaustive 6-digit code enumeration (10^6 combinations)           | Rate limiter blocks after threshold; replay guard prevents reuse of already-accepted time steps                                     |
| Session hijacking            | Stolen session cookie via XSS or network sniffing                 | `HttpOnly`, `Secure`, `SameSite=Strict` cookie flags; session regeneration on privilege escalation                                  |
| Session fixation             | Attacker pre-sets session ID before victim authenticates          | `regenerate()` called after 2FA verification and step-up authentication; `use_strict_mode` rejects uninitialized session IDs        |
| TOTP replay                  | Re-submitting a previously valid TOTP code within the time window | Replay guard keyed on `(identityId, timeStep)` rejects duplicate time steps for the whole span the verifier accepts them            |
| TOTP clock drift abuse       | Submitting codes from far-future or far-past time steps           | Verification window limits accepted time steps (default: 1 step = +/- 30 seconds)                                                   |
| Recovery code guessing       | Brute-forcing 64-bit recovery codes                               | 64-bit entropy (2^64 combinations); keyed BLAKE2b hashing; rate limiter integration                                                 |
| Recovery code race condition | Two concurrent requests consuming the same recovery code          | Atomic `consume()` in `RecoveryCodeStoreInterface`; exactly one request succeeds, the other receives `AlreadyUsed`                  |

### SSO / OAuth threats

| Threat                       | Attack vector                                                      | Mitigation                                                                                                                                                                              |
| ---------------------------- | ------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| State parameter CSRF         | Attacker initiates OAuth flow and tricks victim into completing it | 256-bit random state tokens; one-time consume on verification; TTL expiry (default: 300 seconds)                                                                                        |
| Nonce replay                 | Reusing an ID token nonce across sessions                          | Session-backed nonce storage; one-time consume via `hash_equals()`; verified only from `IdTokenClaims` (post-signature-verification), never from unverified claims                      |
| PKCE downgrade               | Forcing plain code challenge method instead of S256                | S256-only enforcement; `plain` method is not supported                                                                                                                                  |
| Authorization code injection | Substituting a stolen authorization code in the callback           | PKCE verifier bound to state token; code exchange requires matching verifier                                                                                                            |
| Token leakage                | Secrets exposed in logs, error messages, or debug output           | `#[\SensitiveParameter]` on all `$code`, `$secret`, `$accessToken`, `$refreshToken`, `$idToken` parameters; `__debugInfo()` redaction on `OAuthTokenSet`, `ProviderConfig`, `MasterKey` |
| Open redirector              | Manipulating redirect URI to exfiltrate authorization codes        | Redirect URIs resolved from `ProviderConfig` only; `CallbackController` never reads redirect URI from request parameters                                                                |
| ID token signature bypass    | Forged or unsigned ID tokens accepted as valid                     | `alg: "none"` rejected unconditionally; JWKS signature verification required; unsupported algorithms rejected                                                                           |
| ID token claim manipulation  | Tampered claims (wrong issuer, expired, wrong audience)            | Full OIDC claim validation: `iss`, `aud`, `exp`, `iat`, `nonce`, `azp` (required when multi-audience); clock skew tolerance (default: 120 seconds)                                      |

### 2FA-specific threats

| Threat                          | Attack vector                                                | Mitigation                                                                                                                                                                                                    |
| ------------------------------- | ------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| TOTP secret exposure            | Secrets readable in storage, logs, or debug output           | Encrypt-at-rest via `TotpSecretStoreInterface` (authenticated encryption with `identityId` binding); `#[\SensitiveParameter]` annotations; `__debugInfo()` redaction                                          |
| Recovery code plaintext storage | Codes stored unhashed, readable by DB administrators         | keyed BLAKE2b hashing with derived subkey (id=3, context=`rcvrycod`); only hashes stored                                                                                                                      |
| Cross-identity replay           | TOTP secret encrypted for identity A decrypted as identity B | Ciphertext includes `identityId` in the encrypted payload; decryption verifies identity match                                                                                                                 |
| Step-up inheritance             | User A's step-up session mistakenly applied to user B        | Session key scoped per identity: `_pulsar_step_up[{identityId}]`; different identities cannot inherit step-up status                                                                                          |
| Secret leakage to observability | Sensitive values exposed in Studio or event collectors       | `AuthEventCollectorInterface` uses allowlist-based metadata: only `action`, `outcome`, `identity_id`, `purpose`, `reason`, `code_index`, `provider`, `remaining_codes` are emitted; unknown keys are stripped |

### Session threats

| Threat                     | Attack vector                                                   | Mitigation                                                                                                                                              |
| -------------------------- | --------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Fixation                   | Attacker pre-sets session ID                                    | Session regeneration on login, 2FA verification, and step-up authentication                                                                             |
| Idle timeout bypass        | Stale sessions remain valid indefinitely                        | Configurable session lifetime; step-up timeout (default: 15 minutes)                                                                                    |
| Cookie theft               | Session cookie stolen via XSS or man-in-the-middle              | `HttpOnly` (no JavaScript access), `Secure` (HTTPS only), `SameSite=Strict` (no cross-origin sending)                                                   |
| Cross-site request forgery | Attacker triggers state-changing requests from victim's browser | CSRF middleware with token validation on unsafe methods (`POST`, `PUT`, `PATCH`, `DELETE`); origin/referer validation with configurable trusted origins |

### Safe defaults by environment

#### Production

| Setting                          | Default                            | Rationale                                     |
| -------------------------------- | ---------------------------------- | --------------------------------------------- |
| `cookie_secure`                  | `true`                             | HTTPS-only cookie transmission                |
| `cookie_samesite`                | `Strict`                           | No cross-origin cookie sending                |
| `cookie_httponly`                | `true`                             | No JavaScript cookie access                   |
| `regenerate_on_privilege_change` | `true`                             | Session fixation prevention                   |
| `csrf.enabled`                   | `true`                             | CSRF protection on all unsafe methods         |
| `two_factor.allowInMemory`       | `false`                            | In-memory stores emit `WARNING` log           |
| `require_pkce`                   | `true`                             | PKCE S256 required for all SSO flows          |
| `require_nonce`                  | `true`                             | Nonce verification required for OIDC          |
| `allowUnverifiedIdToken`         | `false`                            | ID tokens must be signature-verified          |
| Replay guard                     | Persistent (SQLite minimum)        | Survives restarts                             |
| Recovery code store              | Persistent (DB-backed)             | Atomic consume, survives restarts             |
| TOTP secret store                | Persistent + encrypted (DB-backed) | Encrypt-at-rest with authenticated encryption |

**Production guardrail:** When in-memory stores (`InMemoryTotpSecretStore`, `InMemoryRecoveryCodeStore`, `InMemoryTotpReplayGuard`) are active and `two_factor.allowInMemory` is `false`, the framework emits a `WARNING` log at boot:

```
In-memory 2FA store [InMemoryTotpSecretStore] is active - data will not persist across restarts. Bind a persistent implementation.
```

Set `two_factor.allowInMemory: true` only when you explicitly accept the risk.

#### Development

Same defaults as production (security by default). Exceptions:

- `cookie_secure` can be relaxed for `localhost`
- In-memory stores are acceptable for local development
- `LocalMockProvider` for SSO testing (no network calls)

#### Testing

- `LocalMockProvider` for deterministic SSO flows
- `InMemoryTotpReplayGuard` for replay guard
- `InMemoryRecoveryCodeStore` for recovery code store
- `InMemoryTotpSecretStore` for TOTP secret store
- No network calls, no external dependencies

### Enabling 2FA safely

#### Setup flow (detailed)

1. Call `beginSetup()` with the authenticated identity. Returns four keys, and
   only these four:
   - `secret`: raw binary secret (carry it to step 4, then discard)
   - `secret_base32`: Base32-encoded for manual entry
   - `provisioning_uri`: QR code URI (`otpauth://totp/...`)
   - `recovery_codes`: plaintext codes (display only once, never again)
2. User scans QR code in their authenticator app
3. User enters a TOTP code to confirm setup
4. Call `confirmSetup()` with the identity ID, secret, and code
5. On success, the secret is stored encrypted via `TotpSecretStoreInterface`
6. On failure, `Confirm2faSetupResult.reason` indicates the cause
7. Call `rotateRecoveryCodes()` with the identity ID. **This is the step that
   stores recovery codes.** `beginSetup()` generates a display set and hands it
   back; it hashes nothing and writes nothing to
   `RecoveryCodeStoreInterface`, so in the store-backed mode described below
   the codes shown at step 1 will not verify at login.
   `rotateRecoveryCodes()` builds a `RecoveryCodeSet`, hashes every code into
   it, writes it through the store, and returns `RecoveryCodeRotationResult`
   with `set` (the stored, hashed object) and `plaintextCodes` (what you
   display). Show those and discard the step-1 list.

#### Verification flow (detailed)

1. Call `verifyCode()` with identity ID, code, and purpose
2. The manager loads the secret from `TotpSecretStoreInterface`
3. The verifier checks the code against the current and adjacent time steps
4. The replay guard rejects previously-accepted `(identityId, timeStep)` tuples. The purpose is deliberately outside the key: ASVS 2.8.4 requires a one-time verifier to be redeemable once within its validity period, so a code spent on `Login` cannot afterwards buy a `Setup` or a `StepUp`
5. `Verify2faResult` contains:
   - `verified`: boolean success/failure
   - `reason`: `Valid`, `InvalidCode`, `Replayed`, `Expired`, `NotEnrolled`, `RateLimited`
   - `purpose`: `Login`, `Setup`, `StepUp`
   - `acceptedTimeStep`: the accepted time step (null on failure)
6. On success, the session is regenerated (privilege escalation defense)

#### Recovery code storage

- Codes are hashed with keyed BLAKE2b using a derived subkey (master key id=3, context=`rcvrycod`)
- Only hashes are stored; plaintext codes are shown exactly once
- Input is canonicalized (uppercase, stripped dashes/spaces) before hashing
- Code format: `XXXX-XXXX-XXXX-XXXX` (64-bit entropy, 16 hex characters)
- Legacy format: `XXXX-XXXX` (32-bit entropy, detected by canonical length)

`verifyRecoveryCode()` has two modes, and which one runs is decided by what was
wired, not by an argument:

| Wiring                                                           | Mode         | Behaviour                                                                                                                              |
| ---------------------------------------------------------------- | ------------ | -------------------------------------------------------------------------------------------------------------------------------------- |
| Both `RecoveryCodeHasher` and `RecoveryCodeStoreInterface` bound | Store-backed | Hashes the input and asks the store to consume it atomically. The third argument is ignored. A replayed code audits as `Denied`.       |
| Either one missing                                               | Legacy       | Compares the input against the plaintext `$validCodes` list the caller passes as the third argument. Nothing is consumed or persisted. |

Store-backed is the mode to deploy. Legacy mode exists for applications that
manage their own storage; it cannot detect reuse, because it has nowhere to
record that a code was spent.

#### Recovery code rotation

- Call `rotateRecoveryCodes()` with identity ID
- Generates a new `RecoveryCodeSet`, stores it, invalidates the old set
- Returns `RecoveryCodeRotationResult` with the new set and plaintext codes
- Audit event `2fa_recovery_codes_rotated` is emitted

#### Rate limiting

Implement `TwoFactorRateLimiterInterface` and bind it in the container:

```php
attempt(string $identityId, TwoFactorPurpose $purpose, array $context = []): bool
reset(string $identityId): void
```

The `$context` array supports these keys (populate as needed):

| Key               | Description                    |
| ----------------- | ------------------------------ |
| `ip`              | Client IP address              |
| `user_agent_hash` | Hashed user agent string       |
| `device_id`       | Persistent device fingerprint  |
| `route`           | Route name for step-up context |
| `session_id`      | Hashed session ID              |

When `attempt()` returns `false`, the manager returns `VerifyReason::RateLimited` without attempting verification.

### Enabling SSO safely

#### PKCE requirement

All OAuth flows use PKCE with S256. The `plain` method is not supported. PKCE verifiers are bound to state tokens in the session, preventing tab A/B overwrite in concurrent login flows.

#### State and nonce verification

- **State tokens**: 256-bit random, stored in session with TTL (default: 300 seconds), consumed on verification (one-time use)
- **Nonces**: 256-bit random, stored in session, verified via `hash_equals()` (constant-time comparison), only checked from `IdTokenClaims` (post-signature-verification)

#### ID token verification

The `JwksIdTokenVerifier` enforces strict rules:

1. `alg: "none"` is rejected unconditionally: unsigned tokens are never accepted
2. Unsupported algorithms are rejected: only RS256 and ES256 are supported
3. `kid` handling: required when JWKS has multiple keys; single-key JWKS without `kid` uses that key
4. `aud` handling: must include `clientId`; when multi-valued, `azp` must be present and equal `clientId`
5. `jwksUri` must use HTTPS: validated at config time in `ProviderConfig::fromArray()`
6. Clock skew: applied to `exp`, `iat`, and `nbf` (default: 120 seconds)
7. JWKS caching: in-memory cache with rotation on unknown `kid`

#### Client secret management

- `ProviderConfig` annotates `$clientSecret` with `#[\SensitiveParameter]`
- `__debugInfo()` returns `[REDACTED]` for `clientSecret`
- Store client secrets in environment variables or a secrets manager, never in version control

#### Redirect URI configuration

Redirect URIs are resolved from `ProviderConfig->redirectUri` or derived from the router's named route (`sso.callback`). The `CallbackController` never reads a redirect URI from request parameters, preventing open redirector attacks by design.

#### Provider configuration

```php
ProviderConfig::fromArray('google', [
    'type' => 'oidc',                    // 'oidc' or 'oauth2'
    'client_id' => env('GOOGLE_CLIENT_ID'),
    'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    'authorization_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
    'token_url' => 'https://oauth2.googleapis.com/token',
    'jwks_uri' => 'https://www.googleapis.com/oauth2/v3/certs',
    'issuer' => 'https://accounts.google.com',
    'scopes' => ['openid', 'profile', 'email'],
    'redirect_uri' => '/auth/sso/callback/google',
]);
```

When `type` is `oauth2` (no OIDC), an unexpected `id_token` in the response is rejected unless `allow_unverified_id_token: true` is explicitly set. This is insecure and should not be used in regulated environments.

### Step-up authentication

Step-up re-authentication protects sensitive operations (password changes, payment approvals, admin actions) by requiring a recent 2FA verification.

1. Apply `StepUpMiddleware` to protected routes
2. The middleware checks the session key `_pulsar_step_up[{identityId}]` for a timestamp
3. If the timestamp is missing or older than `stepUpTimeoutMinutes` (default: 15), the request is denied with HTTP 403
4. After successful 2FA verification with `TwoFactorPurpose::StepUp`, call:
   ```php
   StepUpMiddleware::markStepUpAuthenticated($session, $identityId);
   ```
5. The session key is scoped per identity: user A's step-up does not apply to user B

Response format:

- JSON requests (`Accept: application/json` or `X-Requested-With: XMLHttpRequest`): JSON error body
- Browser requests (`Accept: text/html`): HTML error page

### Audit trail

All 2FA operations emit structured audit events via `AuditLogger`:

| Event                           | Category       | Outcome          | Metadata                           |
| ------------------------------- | -------------- | ---------------- | ---------------------------------- |
| `2fa_setup_initiated`           | SecurityEvent  | Success          | `identity_id`                      |
| `2fa_setup_confirmed`           | SecurityEvent  | Success          | `identity_id`                      |
| `2fa_setup_confirmation_failed` | SecurityEvent  | Failure          | `identity_id`, `reason`            |
| `2fa_code_verified`             | Authentication | Success          | `identity_id`, `purpose`           |
| `2fa_code_verification_failed`  | Authentication | Failure / Denied | `identity_id`, `purpose`, `reason` |
| `2fa_code_replayed`             | SecurityEvent  | Denied           | `identity_id`, `purpose`, `reason` |
| `2fa_recovery_code_used`        | Authentication | Success          | `identity_id`, `code_index`        |
| `2fa_recovery_code_replayed`    | SecurityEvent  | Denied           | `identity_id`, `reason`            |
| `2fa_recovery_code_failed`      | Authentication | Failure          | `identity_id`, `reason`            |
| `2fa_recovery_codes_rotated`    | SecurityEvent  | Success          | `identity_id`                      |

Metadata never contains TOTP codes, secrets, or recovery code values. The `reason` field uses `VerifyReason` or `ConsumeReason` enum values.

#### Interpreting audit events

- **Clusters of `2fa_code_verification_failed`** with `reason: invalid_code` for a single identity may indicate brute force
- **`2fa_code_replayed`** events indicate replay attempts (may be benign if a user double-submits, or malicious)
- **`2fa_recovery_code_replayed`** with `reason: already_used` indicates a consumed code was resubmitted
- **`2fa_code_verification_failed`** with `reason: rate_limited` indicates the rate limiter intervened
- **`2fa_code_verification_failed`** with `reason: not_enrolled` indicates a verification attempt for an identity without 2FA configured

### Multi-node deployment

In-memory implementations are suitable for development and testing only. For multi-node production deployments:

#### Replay guard

Bind a persistent `TotpReplayGuardInterface` implementation backed by a shared data store (Redis, database). The composite key `(identityId, timeStep)` must be globally unique across all nodes.

Retention must cover the verifier's whole acceptance envelope, or the guard forgets a code while the verifier still accepts it:

```
TTL = (2 * verificationWindow + 1) * codePeriod + driftPadding
```

At shipped defaults that is `3 * 30 + 30 = 120` seconds. The bundled guards derive this themselves from the `code_period` and `verification_window` you configure; a custom implementation must do the same, and must not shorten it to `windowSteps * period`, which leaves the tail of the envelope unguarded.

Expiry must also be scoped to the identity whose entry it is. A store that retires expired entries globally lets unrelated traffic decide when a victim's blocking record disappears.

**Upgrading from 1.0.0-rc.10 or earlier:** the `auth_totp_replay_guard` table was keyed on `(user_id, purpose, time_step)`, which sold each code once per purpose. Re-key it before deploying — the table holds no durable state, only records younger than one acceptance envelope:

```sql
DROP TABLE auth_totp_replay_guard;
CREATE TABLE auth_totp_replay_guard (
    user_id VARCHAR(36) NOT NULL,
    time_step INTEGER NOT NULL,
    used_at TIMESTAMP NOT NULL,
    PRIMARY KEY (user_id, time_step)
);
CREATE INDEX idx_replay_guard_user_used_at ON auth_totp_replay_guard (user_id, used_at);
```

`SqliteTotpReplayGuard` re-keys itself: it drops its legacy `totp_used` table on first construction.

#### Recovery code store

Bind a persistent `RecoveryCodeStoreInterface` implementation with atomic `consume()`. Database-level constraints (row-level locks or compare-and-swap) ensure exactly-once consumption even under concurrent requests from different nodes.

#### TOTP secret store

Bind a persistent `TotpSecretStoreInterface` implementation that encrypts secrets at rest. The `Encryptor` uses `sodium_crypto_secretbox` (authenticated encryption) with the default derived key (id=1, context=`encrypt_`). If the TOTP store binds `identityId` as a storage key, cross-identity confusion is prevented at the application layer.

#### Session store

Use a shared session backend (Redis, database) so that session-based state (step-up timestamps, SSO state tokens, PKCE verifiers, nonces) is accessible from any node.

### Configuration reference

#### Two-factor authentication (`config/security.php` -> `auth.two_factor`)

| Key                               | Type     | Default    | Accepted                       | Description                             |
| --------------------------------- | -------- | ---------- | ------------------------------ | --------------------------------------- |
| `enabled`                         | `bool`   | `false`    | see below                      | Enable 2FA subsystem                    |
| `issuer`                          | `string` | `'Pulsar'` | visible, ≤ 128 bytes, no colon | TOTP provisioning URI issuer            |
| `code_digits`                     | `int`    | `6`        | 6 to 8                         | TOTP code length                        |
| `code_period`                     | `int`    | `30`       | 15 to 120                      | TOTP time step in seconds               |
| `verification_window`             | `int`    | `1`        | 0 to 2                         | Number of adjacent time steps to accept |
| `recovery_code_count`             | `int`    | `8`        | 1 to 50                        | Number of recovery codes generated      |
| `recovery_code_bytes`             | `int`    | `8`        | 4 or 8                         | Bytes per recovery code (8 = 64-bit)    |
| `step_up_timeout_minutes`         | `int`    | `15`       | 1 to 60                        | Step-up authentication timeout          |
| `recovery_code_algorithm_version` | `int`    | derived    | 1 with 4 bytes, 2 with 8       | Optional; follows `recovery_code_bytes` |
| `allow_in_memory`                 | `bool`   | `false`    | see below                      | Suppress in-memory store warnings       |

Integers may be written as strings of digits, as `env()` returns them. Flags accept a
boolean, `0`/`1`, or `true`/`false`, `yes`/`no`, `on`/`off` in any case. A key left out
takes its default; a value present but unreadable or outside the accepted range, an empty
string included, stops the boot with a `ConfigException` naming
`security.auth.two_factor.<key>`.

#### Social SSO (`extensions/auth/config/auth.php` -> `social`)

| Key               | Type      | Default | Description                         |
| ----------------- | --------- | ------- | ----------------------------------- |
| `enabled`         | `bool`    | `false` | Enable SSO extension                |
| `defaultProvider` | `?string` | `null`  | Default provider name               |
| `requirePkce`     | `bool`    | `true`  | Require PKCE S256 for all flows     |
| `requireNonce`    | `bool`    | `true`  | Require nonce verification for OIDC |
| `stateTtlSeconds` | `int`     | `300`   | State token TTL                     |

#### Security headers (`config/security.php` -> `headers`)

Minimum defaults applied when not overridden:

| Header                   | Value                                      |
| ------------------------ | ------------------------------------------ |
| `X-Content-Type-Options` | `nosniff`                                  |
| `X-Frame-Options`        | `DENY`                                     |
| `Referrer-Policy`        | `strict-origin-when-cross-origin`          |
| `X-XSS-Protection`       | `0`                                        |
| `Permissions-Policy`     | `camera=(), microphone=(), geolocation=()` |

### Cryptographic primitives

Cryptographic operations use libsodium per ADR-0006 (with noted exceptions):

| Purpose                | Primitive                                    | Key derivation                                                |
| ---------------------- | -------------------------------------------- | ------------------------------------------------------------- |
| TOTP secret encryption | XSalsa20-Poly1305 (authenticated encryption) | MasterKey subkey id=1, context=`encrypt_` (default Encryptor) |
| Recovery code hashing  | keyed BLAKE2b                                | MasterKey subkey id=3, context=`rcvrycod`                     |
| Audit chain integrity  | keyed BLAKE2b                                | MasterKey via audit context                                   |
| Master key derivation  | `sodium_crypto_kdf_derive_from_key`          | Single `PULSAR_MASTER_KEY` env var                            |

**Exception:** The Social SSO extension uses OpenSSL for JWT signature verification (RS256, ES256) inside a scoped `JwtSignatureDriverInterface` implementation. This is an extension-scoped dependency; the core framework remains libsodium-only.
