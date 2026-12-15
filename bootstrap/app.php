<?php

use App\Http\Middleware\EnsureFeatureIsOpen;
use App\Http\Middleware\RememberAmbassadorRef;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\StopDeactivatedAccounts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        /*
         | The delegate field app and the donor portal call the API routes from
         | the browser, carrying the session cookie and a CSRF token rather than
         | a bearer token. Without this, auth:sanctum only looks for a token and
         | answers 401, so a queued visit could never sync off the device.
         | Service accounts (T-37) keep working: a token still authenticates.
         */
        $middleware->statefulApi();

        /*
         | T-56 — the defensive response headers, on every route including the
         | API and the signed media route, so nothing is served without them.
         */
        $middleware->append(SecurityHeaders::class);

        /*
         | T-93 — IAM-02, the half of it that was missing: a password that
         | changes, and an account that is switched off, must end the sessions
         | already open.
         |
         | AuthenticateSession ties a session to the password it was opened
         | with, so changing a password — the one thing an administrator can do
         | for an account they suspect — logs that account out everywhere else
         | at once. The panels carried it already; the donor portal, the family
         | page and the session-authenticated API did not, which is to say it
         | was missing exactly where the families and the money are.
         |
         | And deactivation is checked on every request rather than at the
         | panel door alone, so switching an account off takes effect on the
         | next click instead of at the end of the session's two hours.
         */
        $middleware->web(append: [
            AuthenticateSession::class,
            StopDeactivatedAccounts::class,
            // T-485 — `?ref=CODE` on the donation and registration pages.
            RememberAmbassadorRef::class,
        ]);

        $middleware->api(append: [StopDeactivatedAccounts::class]);

        // T-355 — `feature:gift` on a route closes it when the association
        // has. The door answers, not only the heading above it.
        $middleware->alias(['feature' => EnsureFeatureIsOpen::class]);

        /*
         | T-385 — إشعارُ شام كاش. خادمٌ بعيدٌ ينادينا بلا جلسةٍ ولا رمز، وما
         | يُثبِتُ هويّتَه ختمُ حمولتِه بمفتاحِنا — وهذا ما يفحصُه المُستقبِل.
         */
        $middleware->validateCsrfTokens(except: ['shamcash/callback']);

        /*
         | The platform terminates TLS at its edge and forwards over http, so
         | without this Laravel reads the request as insecure: it builds
         | http:// URLs, never sets a Secure cookie and never sends HSTS.
         |
         | T-272 — but only the platform's own proxy may say so. This read
         | `at: '*'`, which trusted every client to declare its own address
         | through `X-Forwarded-For` — and every rate limit in this
         | application is keyed on that address. Measured before the change:
         | twelve failed logins against one account, none refused, by
         | sending a different address each time. The limit is five.
         |
         | The default trusts the loopback and the private ranges, which is
         | where a managed load balancer sits relative to the application —
         | on Cloudways the same host, on AWS the same VPC — so a header
         | forged from the open internet is ignored. A deployment that puts
         | a CDN in front lists that CDN's ranges in SANABEL_TRUSTED_PROXIES
         | instead, and `*` restores the old behaviour for whoever decides
         | they want it.
         |
         | Read from the environment rather than from `config()`, because
         | this closure runs before the configuration files are loaded.
         */
        $proxies = (string) env(
            'SANABEL_TRUSTED_PROXIES',
            '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,fc00::/7'
        );

        $middleware->trustProxies(at: $proxies === '*'
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', $proxies)))));
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // T-442 — the four digits a family answers with are never put back
        // into the session for the form to show again (rule 10).
        $exceptions->dontFlash(['last4']);
    })->create();
