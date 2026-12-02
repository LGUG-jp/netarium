<?php
declare(strict_types=1);

namespace Netarium\Tests\Suites;

use PDO;
use Netarium\Core\ApiException;
use Netarium\Core\Config;
use Netarium\Core\OperationGate;
use Netarium\Services\Monitoring\PingService;
use Netarium\Tests\TestCase;
use Netarium\Tests\TestHttpClient;
class PingTest extends TestCase
{
    private TestHttpClient $client;

    public function __construct(TestHttpClient $client)
    {
        $this->client = $client;
    }

    public function testPingEmptyTargets(): void
    {
        $load = $this->client->get('/api.php?action=load');
        $load->assertOk();

        $res = $this->client->postJson('/api.php?action=ping', [
            'revision' => (int)$load->getJson()['revision'],
            'targets' => [],
        ]);

        $res->assertOk();
        $json = $res->getJson();
        $this->assertTrue($json['ok']);
        $this->assertSame([], $json['results']);
        $this->assertSame(0, $json['summary']['total']);
        $this->assertArrayHasKey('monitor_revision', $json);
        $this->assertArrayHasKey('last_monitored_at', $json);
        $this->assertSame((int)$load->getJson()['monitor_revision'], (int)$json['monitor_revision']);
        $this->assertSame($load->getJson()['last_monitored_at'], $json['last_monitored_at']);
        $after = $this->client->get('/api.php?action=load');
        $after->assertOk();
        $this->assertSame($load->getJson()['devices'], $after->getJson()['devices']);
    }

    public function testPingLoopbackTargetAndRevisionIncrement(): void
    {
        // 1. Get current monitor revision
        $loadRes = $this->client->get('/api.php?action=load');
        $loadRes->assertOk();
        $loadJson = $loadRes->getJson();
        $initMonitorRev = (int)$loadJson['monitor_revision'];

        // 2. Ping 127.0.0.1 for device 3
        $res = $this->client->postJson('/api.php?action=ping', [
            'revision' => (int)$loadJson['revision'],
            'targets' => [
                ['id' => 3, 'ip' => '127.0.0.1'],
            ],
        ]);

        $res->assertOk();
        $json = $res->getJson();
        $this->assertTrue($json['ok']);
        $this->assertSame(1, $json['summary']['total']);
        $this->assertCount(1, $json['results']);

        $result = $json['results'][0];
        $this->assertSame(3, $result['id']);
        $this->assertSame('127.0.0.1', $result['ip']);
        $this->assertTrue(in_array($result['status'], ['green', 'red', 'unknown'], true));
        $this->assertTrue(in_array($result['outcome'], ['success', 'failure', 'timeout'], true));
        $this->assertArrayHasKey('checked_at', $result);
        $this->assertArrayHasKey('response_ms', $result);
        $this->assertArrayHasKey('error', $result);

        // Verify monitor revision incremented
        $this->assertSame($initMonitorRev + 1, (int)$json['monitor_revision']);
        $this->assertNotNull($json['last_monitored_at']);
    }

    public function testPingRestrictedPublicIp(): void
    {
        $load = $this->client->get('/api.php?action=load');
        $load->assertOk();

        $res = $this->client->postJson('/api.php?action=ping', [
            'revision' => (int)$load->getJson()['revision'],
            'targets' => [
                ['id' => 4, 'ip' => '8.8.8.8'], // Public IP
            ],
        ]);

        $res->assertOk();
        $json = $res->getJson();
        $this->assertCount(1, $json['results']);
        $result = $json['results'][0];

        $this->assertSame('unknown', $result['status']);
        $this->assertSame('skipped', $result['outcome']);
        $this->assertTrue((string)$result['error'] !== '');
    }

    public function testPingValidationErrors(): void
    {
        $load = $this->client->get('/api.php?action=load');
        $load->assertOk();
        $revision = (int)$load->getJson()['revision'];

        // 1. targets is not an array
        $resNotArray = $this->client->postJson('/api.php?action=ping', [
            'revision' => $revision,
            'targets' => 'invalid_string',
        ]);
        $resNotArray->assertStatus(400);

        // 2. target with invalid ID
        $resInvalidId = $this->client->postJson('/api.php?action=ping', [
            'revision' => $revision,
            'targets' => [
                ['id' => 0, 'ip' => '127.0.0.1'],
            ],
        ]);
        $resInvalidId->assertStatus(400);

        // 3. Duplicate target ID
        $resDup = $this->client->postJson('/api.php?action=ping', [
            'revision' => $revision,
            'targets' => [
                ['id' => 1, 'ip' => '192.168.1.1'],
                ['id' => 1, 'ip' => '192.168.1.1'],
            ],
        ]);
        $resDup->assertStatus(400);
    }

    public function testPingRejectsStaleDataRevision(): void
    {
        $load = $this->client->get('/api.php?action=load');
        $load->assertOk();

        $res = $this->client->postJson('/api.php?action=ping', [
            'revision' => (int)$load->getJson()['revision'] + 1,
            'targets' => [],
        ]);

        $res->assertStatus(409);
    }

    public function testPingConcurrentDataUpdateAbortsAndPreservesState(): void
    {
        $dbPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'netarium_ping_test_' . bin2hex(random_bytes(6)) . '.sqlite';
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';

        $db = new PDO('sqlite:' . $dbPath);
        \Netarium\Core\Database::initialize($db);
        $externalDb = new PDO('sqlite:' . $dbPath);

        // 重複によるスキップと通常Pingが混在しても、409では全件を反映しない。
        $db->exec("INSERT INTO devices (id, name, type, ip) VALUES (1, 'テスト機器', 'server', '10.0.0.1'), (2, '重複対象', 'server', '10.0.0.2'), (3, '未選択の重複元', 'server', '10.0.0.2')");
        $db->exec("INSERT INTO device_monitor_status (device_id, status) VALUES (1, 'unknown'), (2, 'green'), (3, 'green')");
        $before = $db->query("SELECT * FROM device_monitor_status ORDER BY device_id")->fetchAll(PDO::FETCH_ASSOC);
        $db->exec("INSERT OR REPLACE INTO app_meta (meta_key, meta_value) VALUES ('data_revision', '1'), ('monitor_revision', '1')");

        $subclass = new class($db, $externalDb) extends PingService {
            private PDO $externalDb;
            public function __construct(PDO $db, PDO $externalDb) {
                parent::__construct($db);
                $this->externalDb = $externalDb;
            }
            public function pingHost(string $ip, int $timeoutMs, bool $restrictPrivateOnly): array {
                // Simulate concurrent user incrementing data_revision and updating device IP
                $this->externalDb->exec("UPDATE app_meta SET meta_value = '2' WHERE meta_key = 'data_revision'");
                $this->externalDb->exec("UPDATE devices SET ip = '10.0.0.99' WHERE id = 1");
                return ['status' => 'red', 'outcome' => 'failure', 'response_ms' => null, 'error' => 'error'];
            }
        };

        $config = Config::create();
        try {
            $subclass->executePing([['id' => 2], ['id' => 1, 'ip' => '10.0.0.1']], 1, $config);
            $this->fail('executePing must fail with 409 when data_revision changed during execution');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }

        $this->assertSame($before, $db->query("SELECT * FROM device_monitor_status ORDER BY device_id")->fetchAll(PDO::FETCH_ASSOC));

        // Verify monitor_revision was NOT incremented
        $metaStmt = $db->query("SELECT meta_value FROM app_meta WHERE meta_key = 'monitor_revision'");
        $metaRow = $metaStmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('1', $metaRow['meta_value']);

        unset($db, $externalDb);
        @unlink($dbPath);
    }

    public function testPingDeadlineSavesCompletedAndSkippedResults(): void
    {
        $dbPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'netarium_ping_time_' . bin2hex(random_bytes(6)) . '.sqlite';
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';

        $db = new PDO('sqlite:' . $dbPath);
        \Netarium\Core\Database::initialize($db);

        $db->exec("INSERT INTO devices (id, name, type, ip) VALUES (1, 'テスト機器1', 'server', '10.0.0.1'), (2, 'テスト機器2', 'server', '10.0.0.2'), (3, '未選択機器', 'server', '10.0.0.3')");
        $db->exec("INSERT INTO device_monitor_status (device_id, status, last_checked_at, last_response_ms, last_error) VALUES (1, 'unknown', NULL, NULL, NULL), (2, 'green', '2020-01-01 00:00:00', 1, NULL), (3, 'red', '2020-01-01 00:00:00', NULL, 'previous failure')");
        $db->exec("INSERT OR REPLACE INTO app_meta (meta_key, meta_value) VALUES ('data_revision', '1'), ('monitor_revision', '1')");

        $subclass = new class($db) extends PingService {
            public array $calledIps = [];
            public function pingHost(string $ip, int $timeoutMs, bool $restrictPrivateOnly): array {
                $this->calledIps[] = $ip;
                usleep(25000); // 25ms
                return ['status' => 'green', 'outcome' => 'success', 'response_ms' => 10, 'error' => null];
            }
        };

        $config = Config::create();
        $config['ping_max_duration_ms'] = 10; // 10ms max duration

        $unselectedBefore = $db->query("SELECT * FROM device_monitor_status WHERE device_id = 3")->fetch(PDO::FETCH_ASSOC);
        $result = $subclass->executePing([
            ['id' => 1, 'ip' => '10.0.0.1'],
            ['id' => 2, 'ip' => '10.0.0.2'],
        ], 1, $config);
        $this->assertTrue($result['ok']);
        $this->assertSame(['10.0.0.1'], $subclass->calledIps);
        $this->assertSame(['success', 'skipped'], array_column($result['results'], 'outcome'));
        $this->assertSame(1, $result['summary']['success']);
        $this->assertSame(1, $result['summary']['skipped']);
        $this->assertSame('green', $result['results'][0]['status']);
        $this->assertSame('unknown', $result['results'][1]['status']);
        $this->assertNull($result['results'][1]['response_ms']);
        $this->assertTrue((string)$result['results'][1]['error'] !== '');
        foreach ($result['results'] as $item) {
            $stored = $db->query("SELECT status, last_checked_at AS checked_at, last_response_ms AS response_ms, last_error AS error FROM device_monitor_status WHERE device_id = " . $item['id'])->fetch(PDO::FETCH_ASSOC);
            $this->assertSame($item['status'], $stored['status']);
            $this->assertSame($item['checked_at'], $stored['checked_at']);
            $this->assertSame($item['response_ms'], $stored['response_ms']);
            $this->assertSame($item['error'], $stored['error']);
        }
        $this->assertSame(2, $result['monitor_revision']);
        $this->assertSame($unselectedBefore, $db->query("SELECT * FROM device_monitor_status WHERE device_id = 3")->fetch(PDO::FETCH_ASSOC));

        // 最後の一件が期限を越えて完了しても、その成功結果を保存する。
        $lastResult = $subclass->executePing([['id' => 1]], 1, $config);
        $this->assertSame('success', $lastResult['results'][0]['outcome']);
        $this->assertSame(3, $lastResult['monitor_revision']);

        unset($db);
        @unlink($dbPath);
    }

    public function testPingInternalFailureHidesDetailsInResponseAndStoredStatus(): void
    {
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::initialize($db);
        $db->exec("INSERT INTO devices (id, name, type, ip) VALUES (1, 'テスト機器1', 'server', '10.0.0.1'), (2, 'テスト機器2', 'server', '10.0.0.2')");
        $db->exec("INSERT OR REPLACE INTO app_meta (meta_key, meta_value) VALUES ('data_revision', '1')");
        $service = new class($db) extends PingService {
            public function pingHost(string $ip, int $timeoutMs, bool $restrictPrivateOnly): array
            {
                throw new \RuntimeException('synthetic internal diagnostic');
            }
        };
        $result = $service->executePing([['id' => 1], ['id' => 2, 'ip' => '10.0.0.3'], ['id' => 999]], 1, Config::create());
        $errors = array_column($result['results'], 'error');
        $this->assertSame([
            'Ping処理中に内部エラーが発生しました',
            'Ping処理エラー: 機器情報が更新されています。画面を再読み込みしてください',
            'Ping処理エラー: 対象機器が存在しません',
        ], $errors);
        $this->assertSame(['red', 'red', 'red'], array_column($result['results'], 'status'));
        $this->assertSame(['failure', 'failure', 'failure'], array_column($result['results'], 'outcome'));
        $this->assertSame($errors[0], $db->query('SELECT last_error FROM device_monitor_status WHERE device_id = 1')->fetchColumn());
    }

    public function testWindowsOutputClassifiesTimeoutAndPreservesReasons(): void
    {
        $service = new PingService(new PDO('sqlite::memory:'));
        foreach (['Request timed out.', '要求がタイムアウトしました。'] as $reason) {
            $output = $reason . "\nPing statistics:\nPackets: Sent = 1, Received = 0, Lost = 1\n(100% loss)\nEnd";
            $result = $service->parseWindowsPingOutput($output, 1);
            $this->assertSame('red', $result['status']);
            $this->assertSame('timeout', $result['outcome']);
            $this->assertNull($result['response_ms']);
            $this->assertStringContains($reason, $result['error']);
        }
        foreach (['Destination host unreachable.', '宛先ホストに到達できません。'] as $reason) {
            $result = $service->parseWindowsPingOutput("Reply: TTL=64\n" . $reason, 0);
            $this->assertSame('failure', $result['outcome']);
            $this->assertSame('red', $result['status']);
            $this->assertStringContains($reason, $result['error']);
        }
        $success = $service->parseWindowsPingOutput('Reply: time=2ms TTL=128', 0);
        $this->assertSame('success', $success['outcome']);
        $this->assertSame(2, $success['response_ms']);
        $this->assertNull($success['error']);
    }

    public function testLinuxOutputClassifiesTimeoutAndPreservesReasons(): void
    {
        $service = new PingService(new PDO('sqlite::memory:'));
        $success = $service->parseLinuxPingOutput(
            '64 bytes from 127.0.0.1: icmp_seq=1 ttl=64 time=0.043 ms',
            0
        );
        $this->assertSame('success', $success['outcome']);
        $this->assertSame(1, $success['response_ms']);
        $this->assertNull($success['error']);

        $timeoutText = '1 packets transmitted, 0 received, 100% packet loss, time 0ms';
        $timeout = $service->parseLinuxPingOutput($timeoutText, 1);
        $this->assertSame('red', $timeout['status']);
        $this->assertSame('timeout', $timeout['outcome']);
        $this->assertStringContains($timeoutText, $timeout['error']);

        $unreachable = $service->parseLinuxPingOutput(
            'From 10.0.0.1 icmp_seq=1 Destination Host Unreachable',
            1
        );
        $this->assertSame('failure', $unreachable['outcome']);
    }

    public function testMixedResultsPreserveUnselectedMonitorState(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::initialize($db);
        $insert = $db->prepare("INSERT INTO devices (id, name, type, ip) VALUES (?, ?, 'server', ?)");
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '', 'invalid', '8.8.8.8', '10.0.0.7'] as $index => $ip) {
            $insert->execute([$index + 1, '機器' . ($index + 1), $ip]);
        }
        $db->exec("INSERT INTO device_monitor_status (device_id, status, last_checked_at, last_error) VALUES (7, 'red', '2020-01-01 00:00:00', 'previous failure')");
        $db->exec("INSERT OR REPLACE INTO app_meta (meta_key, meta_value) VALUES ('data_revision', '1'), ('monitor_revision', '1')");
        $service = new class($db) extends PingService {
            public function pingHost(string $ip, int $timeoutMs, bool $restrictPrivateOnly): array {
                $outputs = [
                    '10.0.0.1' => ['Reply: time=1ms TTL=128', 0],
                    '10.0.0.2' => ['Destination host unreachable.', 1],
                    '10.0.0.3' => ['Request timed out.', 1],
                ];
                if (isset($outputs[$ip])) {
                    return $this->parseWindowsPingOutput(...$outputs[$ip]);
                }
                return parent::pingHost($ip, $timeoutMs, $restrictPrivateOnly);
            }
        };
        $before = $db->query("SELECT * FROM device_monitor_status WHERE device_id = 7")->fetch(PDO::FETCH_ASSOC);
        $targets = array_map(static fn(int $id): array => ['id' => $id], range(1, 6));
        $result = $service->executePing($targets, 1, Config::create());
        $this->assertSame(['success', 'failure', 'timeout', 'skipped', 'skipped', 'skipped'], array_column($result['results'], 'outcome'));
        $this->assertSame(1, $result['summary']['success']);
        $this->assertSame(1, $result['summary']['failure']);
        $this->assertSame(1, $result['summary']['timeout']);
        $this->assertSame(3, $result['summary']['skipped']);
        $storedStatuses = $db->query("SELECT status FROM device_monitor_status WHERE device_id <= 6 ORDER BY device_id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['green', 'red', 'red', 'unknown', 'unknown', 'unknown'], $storedStatuses);
        $this->assertSame($before, $db->query("SELECT * FROM device_monitor_status WHERE device_id = 7")->fetch(PDO::FETCH_ASSOC));
        $this->assertSame(6, (int)$db->query("SELECT COUNT(*) FROM device_monitor_status WHERE device_id <> 7")->fetchColumn());
    }

    public function testReachabilityPolicyCoversAllStatesAndManagementAdditionalPairs(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        foreach (['unset', 'reachable', 'unreachable'] as $a) {
            foreach (['unset', 'reachable', 'unreachable', null] as $b) {
                foreach ([false, true] as $additional) {
                    $db = new PDO('sqlite::memory:');
                    \Netarium\Core\Database::initialize($db);
                    $space = $db->prepare('INSERT INTO address_spaces (id, name, ping_reachability) VALUES (?, ?, ?)');
                    $space->execute([1, 'A', $a]);
                    $space->execute([2, 'B', $b ?? 'unset']);
                    $db->exec("INSERT INTO ip_segments (id, address_space_id, cidr) VALUES (1, 1, '10.0.0.0/24'), (2, 2, '10.0.0.0/24')");
                    $insert = $db->prepare("INSERT INTO devices (id, name, type, ip, ip_segment_id) VALUES (?, ?, 'server', ?, ?)");
                    $insert->execute([1, 'A', '10.0.0.1', 1]);
                    $insert->execute([2, 'B', $additional ? '10.0.0.2' : '10.0.0.1', $b === null ? null : 2]);
                    $insert->execute([3, 'unrelated', '10.0.0.3', null]);
                    if ($additional) {
                        $db->prepare("INSERT INTO device_ip_addresses (device_id, ip, segment_id) VALUES (2, '10.0.0.1', ?)")->execute([$b === null ? null : 2]);
                    }
                    $db->exec("INSERT INTO device_monitor_status (device_id, status, last_response_ms) VALUES (1, 'green', 10), (2, 'red', 20), (3, 'green', 30)");
                    $before = $db->query('SELECT * FROM device_monitor_status WHERE device_id IN (2,3) ORDER BY device_id')->fetchAll(PDO::FETCH_ASSOC);
                    $service = new class($db) extends PingService {
                        public array $calls = [];
                        public function pingHost(string $ip, int $timeoutMs, bool $restrictPrivateOnly): array {
                            $this->calls[] = $ip;
                            return ['status' => 'green', 'outcome' => 'success', 'response_ms' => 2, 'error' => null];
                        }
                    };
                    $revision = (new \Netarium\Repositories\AppMetaRepository($db))->getDataRevision();
                    $result = $service->executePing([['id' => 1]], $revision, Config::create());
                    $allowed = $a === 'reachable' && $b === 'unreachable';
                    $this->assertSame($allowed ? ['10.0.0.1'] : [], $service->calls);
                    $this->assertSame($allowed ? 'success' : 'skipped', $result['results'][0]['outcome']);
                    $this->assertSame($allowed ? 2 : null, $result['results'][0]['response_ms']);
                    $this->assertSame($before, $db->query('SELECT * FROM device_monitor_status WHERE device_id IN (2,3) ORDER BY device_id')->fetchAll(PDO::FETCH_ASSOC));
                    if (!$allowed) { $this->assertTrue($result['results'][0]['error'] !== ''); }
                    $policy = \Netarium\Services\Monitoring\PingReachabilityPolicy::decisions(
                        (new \Netarium\Repositories\DeviceIpAddressRepository($db))->getIpRecords(),
                        $db->query('SELECT * FROM address_spaces')->fetchAll(PDO::FETCH_ASSOC)
                    );
                    $expectedReason = $a === 'unreachable' ? 'unreachable'
                        : ($a === 'reachable' && $b === 'reachable' ? 'multiple_reachable'
                        : (($a === 'reachable' && ($b === 'unset' || $b === null)) || ($a === 'unset' && $b === 'reachable') ? 'unresolved'
                        : ($allowed ? null : 'duplicate')));
                    $this->assertSame($expectedReason, $policy[1]['reason_code']);
                    $this->assertCount(2, $policy[1]['records']);
                    // Reverse selection also protects management-vs-additional conflicts.
                    $other = $service->executePing([['id' => 2]], $revision, Config::create());
                    $otherAllowed = $b !== 'unreachable' && ($additional || ($b === 'reachable' && $a === 'unreachable'));
                    $this->assertSame($otherAllowed ? 'success' : 'skipped', $other['results'][0]['outcome']);
                }
            }
        }
    }

    public function testUniqueReachabilityDefaultsAndSameDeviceRegistrations(): void
    {
        $record = ['device_id' => 1, 'device_name' => 'A', 'kind' => 'management', 'ip' => '10.0.0.1',
            'segment_id' => 1, 'address_space_id' => 1];
        foreach (['unset', 'reachable', 'unreachable'] as $state) {
            $spaces = [['id' => 1, 'name' => 'A', 'ping_reachability' => $state]];
            $policy = \Netarium\Services\Monitoring\PingReachabilityPolicy::decisions([$record], $spaces);
            $this->assertSame($state !== 'unreachable', $policy[1]['allowed']);
            $sameDevice = $record;
            $sameDevice['kind'] = 'additional';
            $sameDevice['address_space_id'] = null;
            $policy = \Netarium\Services\Monitoring\PingReachabilityPolicy::decisions([$record, $sameDevice], $spaces);
            $this->assertSame($state !== 'unreachable', $policy[1]['allowed']);
        }
        $record['address_space_id'] = null;
        $policy = \Netarium\Services\Monitoring\PingReachabilityPolicy::decisions([$record], []);
        $this->assertTrue($policy[1]['allowed']);
        $this->assertSame('unset', $policy[1]['records'][0]['ping_reachability']);
    }

    public function testDuplicateManagementIpsAreSkippedAcrossAllRegisteredAddresses(): void
    {
        $cases = [
            // master設定なし／未分類、別空間、分類済み対未分類、他機器の追加IP。
            [null, null, false, false],
            [null, null, false, true],
            [1, 2, false, true],
            [1, null, false, false],
            [null, null, true, false],
            [1, 2, true, true],
        ];
        foreach ($cases as [$firstSegment, $otherSegment, $additional, $selectOther]) {
            $db = new PDO('sqlite::memory:');
            \Netarium\Core\Database::initialize($db);
            if ($firstSegment !== null) {
                $db->exec("INSERT INTO address_spaces (id, name) VALUES (1, 'A'), (2, 'B')");
                $db->exec("INSERT INTO ip_segments (id, address_space_id, cidr) VALUES (1, 1, '10.0.0.0/24'), (2, 2, '10.0.0.0/24')");
            }
            $insert = $db->prepare("INSERT INTO devices (id, name, type, ip, ip_segment_id) VALUES (?, ?, 'server', ?, ?)");
            $insert->execute([1, '重複対象', '10.0.0.1', $firstSegment]);
            $insert->execute([2, '重複元', $additional ? '10.0.0.2' : '10.0.0.1', $otherSegment]);
            $insert->execute([3, '未分類の一意IP', '10.0.0.3', null]);
            $insert->execute([4, '一意IP', '10.0.0.4', $firstSegment]);
            if ($additional) {
                $db->prepare("INSERT INTO device_ip_addresses (device_id, ip, segment_id) VALUES (2, '10.0.0.1', ?)")->execute([$otherSegment]);
            }
            $db->exec("INSERT INTO device_monitor_status (device_id, status, last_checked_at, last_response_ms) VALUES (1, 'green', '2020-01-01 00:00:00', 5), (2, 'green', '2020-01-01 00:00:00', 6)");
            $db->exec("INSERT OR REPLACE INTO app_meta (meta_key, meta_value) VALUES ('data_revision', '1'), ('monitor_revision', '1')");
            $service = new class($db) extends PingService {
                public array $calledIps = [];
                public function pingHost(string $ip, int $timeoutMs, bool $restrictPrivateOnly): array {
                    $this->calledIps[] = $ip;
                    return ['status' => 'green', 'outcome' => 'success', 'response_ms' => 2, 'error' => null];
                }
            };
            $otherBefore = $db->query("SELECT * FROM device_monitor_status WHERE device_id = 2")->fetch(PDO::FETCH_ASSOC);
            $ids = $selectOther ? [1, 2, 3, 4] : [1, 3, 4];
            $result = $service->executePing(array_map(static fn(int $id): array => ['id' => $id], $ids), 1, Config::create());
            $expectedCalls = $selectOther && $additional ? ['10.0.0.2', '10.0.0.3', '10.0.0.4'] : ['10.0.0.3', '10.0.0.4'];
            $this->assertSame($expectedCalls, $service->calledIps);
            $this->assertSame($ids, array_column($result['results'], 'id'));
            foreach ($result['results'] as $row) {
                $duplicate = $row['id'] === 1 || ($row['id'] === 2 && !$additional);
                $this->assertSame($duplicate ? 'skipped' : 'success', $row['outcome']);
                $this->assertSame($duplicate ? 'unknown' : 'green', $row['status']);
                $this->assertSame($duplicate ? null : 2, $row['response_ms']);
                $stored = $db->query("SELECT status, last_checked_at, last_response_ms, last_error FROM device_monitor_status WHERE device_id = " . $row['id'])->fetch(PDO::FETCH_ASSOC);
                $this->assertSame([$row['status'], $row['checked_at'], $row['response_ms'], $row['error']], array_values($stored));
            }
            $this->assertSame($selectOther && !$additional ? 2 : 1, $result['summary']['skipped']);
            $this->assertSame(count($expectedCalls), $result['summary']['success']);
            $this->assertSame(2, $result['monitor_revision']);
            if (!$selectOther) {
                $this->assertSame($otherBefore, $db->query("SELECT * FROM device_monitor_status WHERE device_id = 2")->fetch(PDO::FETCH_ASSOC));
            }

            // 次の要求では正本を再確認し、重複解消後の管理IPは実行できる。
            $db->exec("UPDATE devices SET ip = '10.0.0.2' WHERE id = 2");
            $db->exec("DELETE FROM device_ip_addresses");
            $db->exec("UPDATE app_meta SET meta_value = '2' WHERE meta_key = 'data_revision'");
            $resolved = $service->executePing([['id' => 1]], 2, Config::create());
            $this->assertSame('success', $resolved['results'][0]['outcome']);
            $this->assertSame('10.0.0.1', $service->calledIps[count($service->calledIps) - 1]);
        }
    }

    public function testPingHundredTargetLimitHasNoSideEffectsOnRejection(): void
    {
        $load = $this->client->get('/api.php?action=load');
        $load->assertOk();
        $response = $this->client->postJson('/api.php?action=ping', [
            'revision' => (int)$load->getJson()['revision'],
            'targets' => array_map(static fn(int $id): array => ['id' => $id], range(1, 101)),
        ]);
        $response->assertStatus(400);
        $after = $this->client->get('/api.php?action=load');
        $after->assertOk();
        $this->assertSame($load->getJson()['monitor_revision'], $after->getJson()['monitor_revision']);
        $this->assertSame($load->getJson()['devices'], $after->getJson()['devices']);

        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::initialize($db);
        $insert = $db->prepare("INSERT INTO devices (id, name, type, ip) VALUES (?, ?, 'server', '')");
        foreach (range(1, 100) as $id) {
            $insert->execute([$id, '機器' . $id]);
        }
        $db->exec("INSERT OR REPLACE INTO app_meta (meta_key, meta_value) VALUES ('data_revision', '1')");
        $service = new PingService($db);
        $result = $service->executePing(array_map(static fn(int $id): array => ['id' => $id], range(1, 100)), 1, Config::create());
        $this->assertCount(100, $result['results']);
        $this->assertSame(100, $result['summary']['skipped']);
        $this->assertSame(100, (int)$db->query("SELECT COUNT(*) FROM device_monitor_status")->fetchColumn());
    }

    public function testPingExclusiveLockRejectsConcurrentRequests(): void
    {
        $lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'netarium_ping_lock_' . bin2hex(random_bytes(6)) . '.lock';
        $gate1 = new OperationGate($lockPath);
        $gate1->acquireExclusive('現在、別のPingが実行中です。終了後に再度実行してください');

        $gate2 = new OperationGate($lockPath);
        try {
            $gate2->acquireExclusive('現在、別のPingが実行中です。終了後に再度実行してください');
            $this->fail('Second exclusive acquire must fail with 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        } finally {
            $gate1->release();
            $gate2->release();
            @unlink($lockPath);
        }
    }

    public function testReconcileClearsStaleErrorWhenDeviceBecomesReachable(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::initialize($db);
        $db->exec("INSERT INTO address_spaces (id, name, ping_reachability) VALUES (1, 'Blocked', 'unreachable'), (2, 'OK', 'reachable')");
        $db->exec("INSERT INTO ip_segments (id, address_space_id, cidr) VALUES (1, 1, '192.0.2.0/24'), (2, 2, '198.51.100.0/24')");
        $db->exec("INSERT INTO devices (id, name, type, ip, ip_segment_id) VALUES
            (1, 'Recovering', 'server', '192.0.2.10', 1),
            (2, 'Stable', 'server', '198.51.100.10', 2)");
        $db->exec("INSERT INTO device_monitor_status (device_id, status, last_checked_at, last_response_ms, last_error) VALUES
            (1, 'unknown', NULL, NULL, 'ネットワーク区分が「到達不可」に設定されているため、Pingをスキップしました'),
            (2, 'green', '2026-01-01 00:00:00', 4, NULL)");

        $monitor = new \Netarium\Services\Monitoring\PingReachabilityMonitor($db);
        $before = $monitor->snapshot();
        $db->exec("UPDATE address_spaces SET ping_reachability = 'reachable' WHERE id = 1");
        $changedIds = $monitor->reconcile($before, false);

        $this->assertSame([1], $changedIds);
        $row1 = $db->query("SELECT status, last_checked_at, last_response_ms, last_error FROM device_monitor_status WHERE device_id = 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['status' => 'unknown', 'last_checked_at' => null, 'last_response_ms' => null, 'last_error' => null], $row1);
        $row2 = $db->query("SELECT status, last_checked_at, last_response_ms, last_error FROM device_monitor_status WHERE device_id = 2")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['status' => 'green', 'last_checked_at' => '2026-01-01 00:00:00', 'last_response_ms' => 4, 'last_error' => null], $row2);
    }

    public function testPingServicePreservesUtf8AndDetectsTtlExpiredFailure(): void
    {
        $service = new PingService(new PDO('sqlite::memory:'));
        $utf8Text = "192.0.2.1 からの応答: 転送中に TTL が期限切れになりました。";
        $this->assertSame($utf8Text, $service->convertWindowsCommandOutputToUtf8($utf8Text));

        $jaResult = $service->parseWindowsPingOutput($utf8Text, 0);
        $this->assertSame('red', $jaResult['status']);
        $this->assertSame('failure', $jaResult['outcome']);
        $this->assertStringContains('TTL が期限切れ', (string)$jaResult['error']);

        $enResult = $service->parseWindowsPingOutput("Reply from 192.0.2.254: TTL expired in transit.\n", 0);
        $this->assertSame('red', $enResult['status']);
        $this->assertSame('failure', $enResult['outcome']);
    }
}
