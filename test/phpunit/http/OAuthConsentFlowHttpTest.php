<?php

/**
 * HTTP end-to-end test for the OAuth2 consent flow on public/index.php.
 *
 * Regression test for the bug where validating the consent form did not
 * redirect to the client's redirect_uri: the SSO portal sent
 * "Content-Security-Policy: ... form-action 'self'" on the consent page,
 * and browsers apply form-action to the REDIRECT TARGET of a form
 * submission. The 302 to the cross-origin redirect_uri was therefore
 * aborted (net::ERR_ABORTED) and the user stayed on the consent page,
 * while a plain GET (consent already remembered) redirected fine.
 *
 * The test drives the real flow over HTTP against the smoke router:
 *   seed client + user -> GET /login -> POST /login -> GET /oauth/authorize
 *   (consent page) -> POST /oauth/authorize (decision=allow, remember=1)
 *   -> expect 302 to redirect_uri?code=... -> GET again -> direct 302.
 *
 * @requires PHP >= 8.2
 */

namespace SmartAuth\Tests\Http;

require_once __DIR__ . '/HttpTestCase.php';

class OAuthConsentFlowHttpTest extends HttpTestCase
{
    private const SMOKE_PORT_FALLBACK = 8886;

    /** @var string Client id seeded for this test run */
    private static string $clientId;

    /** @var string Redirect URI registered for the seeded client */
    private static string $redirectUri = 'http://127.0.0.1:33389/mcp-oauth-callback';

    /** @var string PKCE code_challenge (S256 of a fixed verifier) */
    private static string $codeChallenge;

    /** @var array<string,string> Cookie jar (name => value), maintained manually */
    private array $cookies = [];

    public static function setUpBeforeClass(): void
    {
        // Same dedicated-server pattern as OAuthFrontControllerSmokeTest:
        // oauth_smoke_router.php bootstraps Dolibarr only and hands off to
        // public/index.php, and exposes test-only /_test/seed-* routes.
        \PHPUnit\Framework\TestCase::setUpBeforeClass();

        $projectRoot = dirname(__DIR__, 3);
        self::$routerPath = $projectRoot . '/test/http/oauth_smoke_router.php';
        self::$documentRoot = $projectRoot . '/public';

        $envPort = (int) getenv('SMARTAUTH_TEST_BACKEND_PORT');
        $basePort = ($envPort > 0 ? $envPort + 2 : self::SMOKE_PORT_FALLBACK + 2);
        self::$serverPort = self::findAvailablePort($basePort);
        self::$baseUrl = 'http://127.0.0.1:' . self::$serverPort;

        $command = sprintf(
            'php -S 127.0.0.1:%d -t %s %s > /tmp/php_consent_flow_%d.log 2>&1 & echo $!',
            self::$serverPort,
            escapeshellarg(self::$documentRoot),
            escapeshellarg(self::$routerPath),
            self::$serverPort
        );

        $output = [];
        exec($command, $output);
        self::$serverPid = (int) ($output[0] ?? 0);

        if (self::$serverPid <= 0) {
            throw new \RuntimeException('Failed to start consent-flow server');
        }

        $maxAttempts = 50;
        $attempt = 0;
        while ($attempt < $maxAttempts) {
            $socket = @fsockopen('127.0.0.1', self::$serverPort, $errno, $errstr, 0.1);
            if ($socket) {
                fclose($socket);
                break;
            }
            usleep(100000);
            $attempt++;
        }

        if ($attempt >= $maxAttempts) {
            self::stopServer();
            throw new \RuntimeException('Consent-flow server did not start in time');
        }

        self::$clientId = 'smartauth_consent_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $verifier = 'consent-flow-verifier-' . bin2hex(random_bytes(8));
        self::$codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServer();

        $ramDiskPath = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $ramDbPath = $ramDiskPath . '/smartauth_oauth_smoke_port_' . self::$serverPort . '.sdb';
        @unlink($ramDbPath . '.ready');
        @unlink($ramDbPath);

        $projectRoot = dirname(__DIR__, 3);
        $originalDbPath = $projectRoot . '/vendor/cap-rel/dolibarr-integration-sqlite/documents/database_dolibarr.sdb';
        if (is_link($originalDbPath)) {
            @unlink($originalDbPath);
        }
        if (file_exists($originalDbPath . '.backup')) {
            @copy($originalDbPath . '.backup', $originalDbPath);
            @unlink($originalDbPath . '.backup');
        }

        \PHPUnit\Framework\TestCase::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = [];
    }

    /**
     * Like parent::request() but maintains a manual cookie jar so the PHP
     * session cookie (DOLSESSID_*) and the JWT session cookie survive
     * across requests, exactly like a browser.
     */
    private function requestWithCookies(string $method, string $path, array $body = []): array
    {
        $headers = [];
        if (!empty($this->cookies)) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $headers['Cookie'] = implode('; ', $pairs);
        }

        $response = $this->request($method, $path, $body, $headers);

        foreach ($response['headers']['set-cookie'] ?? [] as $setCookie) {
            if (preg_match('/^([^=]+)=([^;]*)/', $setCookie, $m)) {
                if ($m[2] === '' || strpos($setCookie, 'expires=Thu, 01 Jan 1970') !== false) {
                    unset($this->cookies[$m[1]]);
                } else {
                    $this->cookies[$m[1]] = $m[2];
                }
            }
        }

        return $response;
    }

    private function authorizeUrl(string $scope = 'openid dolibarr_api'): string
    {
        return '/oauth/authorize?response_type=code'
            . '&client_id=' . urlencode(self::$clientId)
            . '&code_challenge=' . self::$codeChallenge
            . '&code_challenge_method=S256'
            . '&redirect_uri=' . urlencode(self::$redirectUri)
            . '&state=consent-flow-state'
            . '&scope=' . urlencode($scope);
    }

    private function extractCsrfToken(string $html): string
    {
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m)) {
            $this->fail('No csrf_token found in HTML page');
        }
        return $m[1];
    }

    /**
     * Full consent flow: seed, login, consent page, POST allow.
     * Asserts the POST answers a 302 to the redirect_uri carrying a code,
     * and that a second GET redirects immediately (consent remembered).
     */
    public function testConsentSubmitRedirectsToClientRedirectUri(): void
    {
        // Seed the OAuth2 client (loopback redirect URI, PKCE required) and
        // an internal user able to log in on the SSO portal.
        $seed = $this->get('/_test/seed-oauth-client?client_id=' . urlencode(self::$clientId)
            . '&redirect_uris=' . urlencode(self::$redirectUri)
            . '&scopes=openid,dolibarr_api&require_pkce=1');
        $this->assertSame(200, $seed['statusCode'], 'seed-oauth-client failed: ' . substr($seed['body'], 0, 300));
        $this->assertGreaterThan(0, (int) ($seed['json']['client_pk'] ?? -1), 'seed-oauth-client did not create the client');

        $seedUser = $this->get('/_test/seed-user?login=consentflow&pass=ConsentFlow1!');
        $this->assertSame(200, $seedUser['statusCode'], 'seed-user failed: ' . substr($seedUser['body'], 0, 300));
        $this->assertGreaterThan(0, (int) ($seedUser['json']['user_id'] ?? -1), 'seed-user did not create the user');

        // GET /login to obtain the login CSRF token (and the session cookie)
        $loginPage = $this->requestWithCookies('GET', '/login');
        $this->assertSame(200, $loginPage['statusCode']);
        $loginCsrf = $this->extractCsrfToken($loginPage['body']);

        // POST /login -> 302
        $loginPost = $this->requestWithCookies('POST', '/login', [
            'username' => 'consentflow',
            'password' => 'ConsentFlow1!',
            'csrf_token' => $loginCsrf,
        ]);
        $this->assertSame(302, $loginPost['statusCode'], 'POST /login not 302. Body: ' . substr($loginPost['body'], 0, 300));

        // GET /oauth/authorize -> consent page (200 HTML)
        $consentPage = $this->requestWithCookies('GET', $this->authorizeUrl());
        $this->assertSame(200, $consentPage['statusCode'], 'Expected consent page 200, got ' . $consentPage['statusCode']);
        $this->assertStringContainsString('Demande d\'autorisation', $consentPage['body']);
        $consentCsrf = $this->extractCsrfToken($consentPage['body']);

        // Regression assertion: the portal CSP must NOT carry
        // "form-action 'self'", otherwise browsers block the cross-origin
        // 302 redirect that follows the consent POST.
        $csp = $consentPage['headers']['content-security-policy'][0] ?? '';
        $this->assertStringNotContainsString('form-action', $csp, "Portal CSP still has form-action, which blocks the OAuth2 redirect after the consent POST. CSP: $csp");

        // POST /oauth/authorize with decision=allow + remember -> MUST be a
        // 302 to redirect_uri?code=...&state=...
        $post = $this->requestWithCookies('POST', '/oauth/authorize', [
            'csrf_token' => $consentCsrf,
            'decision' => 'allow',
            'remember' => '1',
        ]);
        $this->assertSame(
            302,
            $post['statusCode'],
            'Consent POST did not redirect (stays on consent page). Body: ' . substr($post['body'], 0, 300)
        );
        $location = $post['headers']['location'][0] ?? '';
        $this->assertStringStartsWith(self::$redirectUri . '?', $location, 'Consent POST redirect Location is not the client redirect_uri: ' . $location);
        $this->assertStringContainsString('code=', $location);
        $this->assertStringContainsString('state=consent-flow-state', $location);

        // Second GET with consent remembered -> direct 302 (no consent page)
        $again = $this->requestWithCookies('GET', $this->authorizeUrl());
        $this->assertSame(302, $again['statusCode'], 'Second authorize GET should redirect directly (consent remembered)');
        $location2 = $again['headers']['location'][0] ?? '';
        $this->assertStringStartsWith(self::$redirectUri . '?', $location2);
        $this->assertStringContainsString('code=', $location2);
    }
}
