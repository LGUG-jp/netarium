<?php
declare(strict_types=1);

namespace Netarium\Tests\Suites;

use Netarium\Tests\TestCase;
use Netarium\Tests\TestHttpClient;
use Netarium\Tests\TestServer;

final class SecurityHeadersTest extends TestCase
{
    public function __construct(private TestHttpClient $client) {}

    public function testNonceMatchesExecutableElementsAndChangesEveryResponse(): void
    {
        $first = $this->client->get('/index.php')->assertStatus(200);
        $second = $this->client->get('/index.php')->assertStatus(200);
        $nonces = [];
        foreach ([$first, $second] as $response) {
            $this->assertStringContains('no-store', $response->getHeader('Cache-Control') ?? '');
            $policy = $response->getHeader('Content-Security-Policy') ?? '';
            $this->assertMatchesRegex("/'nonce-([A-Za-z0-9+\/=]+)'/", $policy);
            preg_match("/'nonce-([A-Za-z0-9+\/=]+)'/", $policy, $match);
            $nonce = $match[1];
            $this->assertSame(32, strlen((string)base64_decode($nonce, true)));
            $nonces[] = $nonce;
            preg_match_all('/<(script|style)\b([^>]*)>(.*?)<\/\1>/s', $response->getBody(), $elements, PREG_SET_ORDER);
            foreach ($elements as $element) {
                if ($element[1] === 'script' && preg_match('/\bsrc=/', $element[2])) continue;
                preg_match('/\bnonce="([^"]+)"/', $element[2], $attribute);
                $this->assertSame($nonce, html_entity_decode($attribute[1] ?? '', ENT_QUOTES, 'UTF-8'));
            }
            $this->assertStringContains("script-src-attr 'none'", $policy);
            $this->assertStringContains("style-src-attr 'none'", $policy);
            $this->assertFalse(str_contains($policy, 'unsafe-inline'));
            $this->assertFalse(str_contains($policy, 'unsafe-eval'));
            $this->assertFalse(str_contains($policy, 'upgrade-insecure-requests'));
            $this->assertFalse(str_contains($policy, 'block-all-mixed-content'));
            $this->assertSame('SAMEORIGIN', $response->getHeader('X-Frame-Options'));
            $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
            $this->assertSame('same-origin', $response->getHeader('Referrer-Policy'));
            $this->assertStringContains("frame-ancestors 'self'", $policy);
        }
        $this->assertNotSame($nonces[0], $nonces[1]);
    }

    public function testDenialsAndRedirectsRetainCspWithoutForcingHttps(): void
    {
        $client = new TestHttpClient($this->client->getBaseUrl());
        $page = $client->get('/index.php', ['Host' => 'netarium.example.test', 'X-Forwarded-Proto' => 'https'])->assertStatus(302);
        $this->assertSame('login.php', $page->getHeader('Location'));
        $api = $client->get('/api.php?action=load')->assertStatus(401);
        foreach ([$page, $api] as $response) {
            $this->assertStringContains("object-src 'none'", $response->getHeader('Content-Security-Policy') ?? '');
            $this->assertNull($response->getHeader('Strict-Transport-Security'));
            $this->assertNull($response->getHeader('Content-Security-Policy-Report-Only'));
            $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
            $this->assertSame('SAMEORIGIN', $response->getHeader('X-Frame-Options'));
            $this->assertSame('same-origin', $response->getHeader('Referrer-Policy'));
        }
    }

    public function testClientCannotDisableHeadersByClaimingToBeIis(): void
    {
        $client = new TestHttpClient($this->client->getBaseUrl());
        $response = $client->get('/login.php', [
            'Server-Software' => 'Microsoft-IIS/10.0',
            'X-Server-Software' => 'Microsoft-IIS/10.0',
        ])->assertStatus(200);
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $response->getHeader('X-Frame-Options'));
        $this->assertSame('same-origin', $response->getHeader('Referrer-Policy'));
    }

    public function testReportOnlyAndExplicitHstsOnTrustedHttpsOnly(): void
    {
        // HTTPSは試験専用prependで合成する。TLS／ブラウザのHSTS記憶は実IIS受入で確認する。
        $fixture = sys_get_temp_dir() . '/netarium_headers_' . bin2hex(random_bytes(8));
        mkdir($fixture . '/src/Core', 0700, true);
        mkdir($fixture . '/config', 0700, true);
        copy(dirname(__DIR__, 2) . '/src/Core/Config.php', $fixture . '/src/Core/Config.php');
        $config = $fixture . '/config/app.php';
        $prepend = $fixture . '/prepend.php';
        file_put_contents($config, "<?php return ['csp_report_only'=>true, 'hsts_max_age'=>300];");
        file_put_contents($prepend, '<?php require_once ' . var_export($fixture . '/src/Core/Config.php', true)
            . '; if (($_SERVER["HTTP_X_NETARIUM_TEST_HTTPS"] ?? "") === "on") { $_SERVER["HTTPS"] = "on"; }');
        $server = new TestServer(null, $prepend);
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $http = $client->get('/login.php', ['X-Forwarded-Proto' => 'https'])->assertStatus(200);
            $https = $client->get('/login.php', ['X-Netarium-Test-Https' => 'on'])->assertStatus(200);
            $this->assertNull($http->getHeader('Strict-Transport-Security'));
            $this->assertSame('max-age=300', $https->getHeader('Strict-Transport-Security'));
            foreach ([$http, $https] as $response) {
                $this->assertNull($response->getHeader('Content-Security-Policy'));
                $this->assertStringContains("script-src-attr 'none'", $response->getHeader('Content-Security-Policy-Report-Only') ?? '');
            }
            file_put_contents($config, "<?php return ['hsts_max_age'=>0];");
            $reset = $client->get('/login.php', ['X-Netarium-Test-Https' => 'on'])->assertStatus(200);
            $this->assertSame('max-age=0', $reset->getHeader('Strict-Transport-Security'));
            $this->assertNull($reset->getHeader('Content-Security-Policy-Report-Only'));
            $this->assertStringContains("script-src-attr 'none'", $reset->getHeader('Content-Security-Policy') ?? '');
            file_put_contents($config, '<?php return [];');
            $disabled = $client->get('/login.php', ['X-Netarium-Test-Https' => 'on'])->assertStatus(200);
            $this->assertNull($disabled->getHeader('Strict-Transport-Security'));

            file_put_contents($config, '<?php return [');
            $unhealthy = $client->get('/healthcheck.php')->assertStatus(503);
            $this->assertStringContains('no-store', $unhealthy->getHeader('Cache-Control') ?? '');
            $this->assertStringContains('application/json', $unhealthy->getHeader('Content-Type') ?? '');
            $this->assertSame(['status' => 'unavailable'], json_decode($unhealthy->getBody(), true));
        } finally {
            $server->stop();
            unlink($prepend);
            unlink($config);
            unlink($fixture . '/src/Core/Config.php');
            rmdir($fixture . '/src/Core');
            rmdir($fixture . '/src');
            rmdir($fixture . '/config');
            rmdir($fixture);
        }
    }

    public function testHealthcheckEndpointReturnsOkWithoutSessionOrSecrets(): void
    {
        $client = new TestHttpClient($this->client->getBaseUrl());
        $response = $client->get('/healthcheck.php')->assertStatus(200);
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertStringContains('no-store', $response->getHeader('Cache-Control') ?? '');
        $this->assertStringContains('application/json', $response->getHeader('Content-Type') ?? '');
        $this->assertNull($response->getHeader('Set-Cookie'));
        $body = json_decode($response->getBody(), true);
        $this->assertSame(['status' => 'ok'], $body);

        // When database schema is incompatible or corrupt, healthcheck returns 503 without leaking paths/details
        $server = new TestServer();
        try {
            $server->start();
            file_put_contents($server->getDbPath(), 'corrupted-sqlite-header-bytes');
            $badClient = new TestHttpClient($server->getBaseUrl());
            $unhealthy = $badClient->get('/healthcheck.php')->assertStatus(503);
            $this->assertNull($unhealthy->getHeader('Set-Cookie'));
            $this->assertSame(['status' => 'unavailable'], json_decode($unhealthy->getBody(), true));
        } finally {
            $server->stop();
        }
    }

    public function testStaticCspDeliveryBoundariesAndSessionGcLifetime(): void
    {
        $root = dirname(__DIR__, 2);
        $webConfig = (string)file_get_contents($root . '/public/web.config');
        $this->assertStringContains('<location path="healthcheck.php">', $webConfig);

        $apacheConf = (string)file_get_contents($root . '/docker/apache.conf');
        $this->assertMatchesRegex('/<FilesMatch\s+"[^"]*html\?[^"]*">/', $apacheConf);

        $helpHtml = (string)file_get_contents($root . '/public/help.html');
        $this->assertFalse((bool)preg_match('/\bstyle\s*=/i', $helpHtml), 'help.html must not contain inline style attributes');

        $phpIni = parse_ini_file($root . '/docker/php.ini', false, INI_SCANNER_TYPED);
        $this->assertSame(43200, $phpIni['session.gc_maxlifetime'] ?? null);
        $this->assertTrue(
            in_array($phpIni['session.upload_progress.enabled'] ?? null, [0, false], true),
            'Docker must disable session upload progress'
        );

        $tmpStorage = sys_get_temp_dir() . '/netarium_session_gc_' . bin2hex(random_bytes(6));
        mkdir($tmpStorage, 0700, true);
        try {
            $cmd = [
                PHP_BINARY,
                '-r',
                '$_ENV["NETARIUM_STORAGE_DIR"] = ' . var_export($tmpStorage, true) . ';'
                . 'require ' . var_export($root . '/bootstrap.php', true) . ';'
                . 'startAppSession();'
                . 'echo ini_get("session.gc_maxlifetime");',
            ];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertTrue(is_resource($proc));
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($proc), $err);
            $this->assertTrue((int)$out >= APP_SESSION_ABSOLUTE_SECONDS);
        } finally {
            foreach (glob($tmpStorage . '/sessions/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpStorage . '/sessions');
            @rmdir($tmpStorage);
        }
    }
}
