<?php
declare(strict_types=1);

namespace Netarium\Tests\Suites;

use Netarium\Tests\TestCase;
use Netarium\Tests\TestHttpClient;
use PDO;

class ResourceSaveTest extends TestCase
{
    public function __construct(private TestHttpClient $client) {}

    private function load(?TestHttpClient $client = null): array
    {
        return ($client ?? $this->client)->get('/api.php?action=load')->assertOk()->getJson();
    }

    private function secondClient(): TestHttpClient
    {
        $client = new TestHttpClient($this->client->getBaseUrl());
        $this->assertTrue($client->login('admin', 'admin123'));
        return $client;
    }

    private function save(array $devices = [], array $views = [], ?TestHttpClient $client = null): array
    {
        return ($client ?? $this->client)->postJson('/api.php?action=save_resources', [
            'devices' => $devices, 'views' => $views,
        ])->assertOk()->getJson();
    }

    private function deviceOperation(array $device, string $operation = 'update'): array
    {
        return ['operation' => $operation, 'id' => (int)$device['id'],
            'expected_revision' => (int)$device['resource_revision'], 'device' => $device];
    }

    private function viewOperation(array $data, array $view): array
    {
        $id = (int)$view['id'];
        return ['operation' => 'update', 'id' => $id,
            'expected_revision' => (int)$view['resource_revision'], 'view' => $view,
            'placements' => array_values(array_filter($data['placements'], static fn($p) => (int)$p['view_id'] === $id)),
            'view_link_routes' => array_values(array_filter($data['view_link_routes'], static fn($r) => (int)$r['view_id'] === $id)),
            'rack_settings' => array_values(array_filter($data['rack_settings'] ?? [], static fn($r) => (int)$r['view_id'] === $id))[0] ?? null,
            'rack_mounts' => array_values(array_filter($data['rack_mounts'] ?? [], static fn($r) => (int)$r['view_id'] === $id)),
            'rack_shelves' => array_values(array_filter($data['rack_shelves'] ?? [], static fn($r) => (int)$r['view_id'] === $id)),
            'floor_rack_placements' => array_values(array_filter($data['floor_rack_placements'] ?? [], static fn($r) => (int)$r['floor_view_id'] === $id)),
            'rack_shelf_devices' => array_values(array_filter($data['rack_shelf_devices'] ?? [],
                static fn($r) => in_array($r['shelf_id'], array_column(array_filter($data['rack_shelves'] ?? [],
                    static fn($s) => (int)$s['view_id'] === $id), 'id'), true))),
            'canvas_notes' => array_values(array_filter($data['canvas_notes'], static fn($n) => (int)$n['view_id'] === $id))];
    }

    private function find(array $rows, int $id): array
    {
        foreach ($rows as $row) {
            if ((int)$row['id'] === $id) {
                return $row;
            }
        }
        $this->fail("対象ID {$id} が見つかりません");
    }

    public function testAdditionalIpv4LifecycleOwnershipAndRollback(): void
    {
        $server = new \Netarium\Tests\TestServer();
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($client->login('admin', 'admin123'));
            $created = $this->save([[
                'operation' => 'create', 'id' => 980001,
                'device' => ['name' => 'IPv4 owner', 'ip' => '', 'ip_conflicts_confirmed' => true, 'additional_ips' => [
                    ['ip' => '192.0.2.41', 'label' => '業務用', 'sort_order' => 0],
                    ['id' => null, 'ip' => '192.0.2.42', 'label' => str_repeat('あ', 100), 'sort_order' => 1],
                ]],
            ], [
                'operation' => 'create', 'id' => 980002,
                'device' => ['name' => 'IPv4 other', 'ip' => '192.0.2.41', 'ip_conflicts_confirmed' => true],
            ]], [], $client);
            $id = (int)$created['id_maps']['devices'][980001];
            $db = new PDO('sqlite:' . $server->getDbPath());
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec("UPDATE device_monitor_status SET status = 'green', last_checked_at = '2026-01-01 00:00:00' WHERE device_id = {$id}");
            $otherId = (int)$created['id_maps']['devices'][980002];
            $data = $this->load($client);
            $device = $this->find($data['devices'], $id);
            $this->assertSame(2, count($device['additional_ips']));
            $originalIds = array_column($device['additional_ips'], 'id');
            $stale = $this->deviceOperation($device);
            $device['additional_ips'] = array_reverse($device['additional_ips']);
            $device['additional_ips'][0]['sort_order'] = 0;
            $device['additional_ips'][1]['sort_order'] = 1;
            $device['additional_ips'][0]['label'] = '更新';
            $this->save([$this->deviceOperation($device)], [], $client);
            $client->postJson('/api.php?action=save_resources', ['devices' => [$stale], 'views' => []])->assertStatus(409);
            $data = $this->load($client);
            $device = $this->find($data['devices'], $id);
            $this->assertSame('green', $db->query("SELECT status FROM device_monitor_status WHERE device_id = {$id}")->fetchColumn());
            $this->assertSame(array_reverse($originalIds), array_column($device['additional_ips'], 'id'));
            foreach ([
                array_replace($device, ['ip' => '192.0.2.41']),
                array_replace($device, ['additional_ips' => [['ip' => '2001:db8::1']]]),
                array_replace($device, ['additional_ips' => [['ip' => '192.0.2.43', 'label' => str_repeat('あ', 101)]]]),
                array_replace($device, ['additional_ips' => [['ip' => '192.0.2.43'], ['ip' => '192.0.2.43']]]),
            ] as $bad) {
                $client->postJson('/api.php?action=save_resources', ['devices' => [$this->deviceOperation($bad)], 'views' => []])->assertStatus(400);
                $this->assertSame($device, $this->find($this->load($client)['devices'], $id));
            }
            $other = $this->find($data['devices'], $otherId);
            $bad = $other;
            $bad['additional_ips'] = [$device['additional_ips'][0]];
            $changed = $device;
            $changed['name'] = 'Must roll back';
            $client->postJson('/api.php?action=save_resources', [
                'devices' => [$this->deviceOperation($changed), $this->deviceOperation($bad)], 'views' => [],
            ])->assertStatus(400);
            $this->assertSame($device, $this->find($this->load($client)['devices'], $id));
            $viewer = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($viewer->login('viewer', 'viewer123'));
            $viewer->postJson('/api.php?action=save_resources', ['devices' => [$this->deviceOperation($device)], 'views' => []])->assertStatus(403);

            $legacyLabel = "  \x00旧用途\x1F  ";
            $db->prepare('UPDATE device_ip_addresses SET label = ? WHERE id = ?')
                ->execute([$legacyLabel, $device['additional_ips'][0]['id']]);
            $device = $this->find($this->load($client)['devices'], $id);
            $this->assertSame($legacyLabel, $device['additional_ips'][0]['label']);

            $changed = $device;
            $changed['additional_ips'][0]['label'] .= '変更';
            $added = $device;
            $added['additional_ips'][] = ['ip' => '192.0.2.43', 'label' => "\x00new\x0B"];
            $copied = $other;
            $copied['additional_ips'] = [$device['additional_ips'][0]];
            foreach ([$changed, $added, $copied] as $bad) {
                $client->postJson('/api.php?action=save_resources', ['devices' => [$this->deviceOperation($bad)], 'views' => []])
                    ->assertStatus(400);
            }
            $device['memo'] = '既存の用途を変えずに更新';
            $this->save([$this->deviceOperation($device)], [], $client);
            $data = $this->load($client);
            $client->postJson('/api.php?action=save', $data)->assertOk();
            $device = $this->find($this->load($client)['devices'], $id);
            $this->assertSame($legacyLabel, $device['additional_ips'][0]['label']);

            $legacy = $device;
            unset($legacy['additional_ips']);
            $legacy['memo'] = 'Legacy client';
            $this->save([$this->deviceOperation($legacy)], [], $client);
            $data = $this->load($client);
            $preserved = $this->find($data['devices'], $id)['additional_ips'];
            $this->assertSame($device['additional_ips'], $preserved);
            foreach ($data['devices'] as &$row) { unset($row['additional_ips']); }
            unset($row);
            $client->postJson('/api.php?action=save', $data)->assertOk();
            $data = $this->load($client);
            $device = $this->find($data['devices'], $id);
            $this->assertSame($preserved, $device['additional_ips']);
            foreach ($data['devices'] as &$row) {
                if ((int)$row['id'] === $id) {
                    $row['additional_ips'][] = ['ip' => '192.0.2.44', 'label' => '全体保存', 'sort_order' => 2];
                }
            }
            unset($row);
            $client->postJson('/api.php?action=save', $data)->assertOk();
            $device = $this->find($this->load($client)['devices'], $id);
            $this->assertSame(3, count($device['additional_ips']));
            $this->assertSame($preserved[0]['id'], $device['additional_ips'][0]['id']);
            $device['additional_ips'] = [$device['additional_ips'][0]];
            $this->save([$this->deviceOperation($device)], [], $client);
            $device = $this->find($this->load($client)['devices'], $id);
            $this->assertSame(1, count($device['additional_ips']));
            $device['ip'] = '192.0.2.45';
            $this->save([$this->deviceOperation($device)], [], $client);
            $this->assertSame('unknown', $db->query("SELECT status FROM device_monitor_status WHERE device_id = {$id}")->fetchColumn());
            $device = $this->find($this->load($client)['devices'], $id);
            $this->save([['operation' => 'delete', 'id' => $id, 'expected_revision' => (int)$device['resource_revision']]], [], $client);
            $this->assertFalse(in_array($id, array_map('intval', array_column($this->load($client)['devices'], 'id')), true));
        } finally {
            $server->stop();
        }
    }

    public function testIpv4MigrationPreservesDevicesAndEnumeratesEveryRecord(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::configure($db);
        foreach (range(1, 16) as $version) { ('migrateDatabaseToVersion' . $version)($db); }
        $db->exec("INSERT INTO devices(id,name,type,ip) VALUES (1,'Owner','other','192.0.2.1'),(2,'Other','other','192.0.2.1')");
        $before = $db->query('SELECT * FROM devices ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        migrateDatabase($db);
        $columns = implode(',', array_keys($before[0]));
        $this->assertSame($before, $db->query("SELECT $columns FROM devices ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
        $this->assertSame([null, null], $db->query('SELECT ip_segment_id FROM devices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $repo = new \Netarium\Repositories\DeviceIpAddressRepository($db);
        $this->assertSame([], $repo->getByDeviceIds());
        $db->beginTransaction();
        $repo->saveForDevice(1, [['ip' => '192.0.2.2']], '192.0.2.1');
        $db->commit();
        $records = $repo->getIpRecords();
        $this->assertSame(3, count($records));
        $this->assertSame(2, count(array_filter($records, static fn(array $row): bool => $row['ip'] === '192.0.2.1')));
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM devices WHERE id = 1')->fetchColumn() > (int)$before[0]['resource_revision']);
        $this->assertSame((int)$before[1]['resource_revision'], (int)$db->query('SELECT resource_revision FROM devices WHERE id = 2')->fetchColumn());
        $db->exec("UPDATE devices SET ip = '192.0.2.2' WHERE id = 2");
        $diagnosis = (new \Netarium\Services\Quality\QualityDiagnosticService($db))->diagnoseDataQuality([]);
        $duplicates = array_values(array_filter($diagnosis, static fn(array $issue): bool => $issue['code'] === 'duplicate_ip'));
        $this->assertSame(1, count($duplicates));
        $this->assertSame('warning', $duplicates[0]['severity']);
        $this->assertSame(2, count($duplicates[0]['details']['ip_records']));
        $this->assertTrue(in_array('additional', array_column($duplicates[0]['details']['ip_records'], 'kind'), true));
        $db->exec('DELETE FROM devices WHERE id = 1');
        $this->assertSame([], $repo->getByDeviceIds());
    }

    public function testFloorRackPlacementLifecycleAndDeleteConflict(): void
    {
        $server = new \Netarium\Tests\TestServer();
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($client->login('admin', 'admin123'));
            $create = static fn(int $id, string $type): array => [
                'operation' => 'create', 'id' => $id,
                'view' => ['name' => "Floor rack {$id}", 'view_type' => $type],
                'placements' => [], 'view_link_routes' => [], 'canvas_notes' => [],
                'floor_rack_placements' => [],
                'rack_settings' => $type === 'rack' ? ['view_id' => $id, 'total_u' => 42, 'location' => ''] : null,
                'rack_mounts' => [], 'rack_shelves' => [], 'rack_shelf_devices' => [],
            ];
            $created = $this->save([], [$create(990001, 'floor'), $create(990002, 'rack'), $create(990003, 'floor')], $client);
            $floorId = (int)$created['id_maps']['views'][990001];
            $rackId = (int)$created['id_maps']['views'][990002];
            $otherId = (int)$created['id_maps']['views'][990003];
            $data = $this->load($client);
            $floor = $this->viewOperation($data, $this->find($data['views'], $floorId));
            $floor['floor_rack_placements'] = [['floor_view_id' => $floorId, 'rack_view_id' => $rackId, 'x' => -12.5, 'y' => 45]];
            $saved = $this->save([], [$floor], $client);
            $this->assertSame($rackId, (int)$saved['floor_rack_placements'][0]['rack_view_id']);
            $data = $this->load($client);
            $this->assertSame(-12.5, (float)$data['floor_rack_placements'][0]['x']);
            $other = $this->viewOperation($data, $this->find($data['views'], $otherId));
            $other['floor_rack_placements'] = [array_replace($data['floor_rack_placements'][0], ['floor_view_id' => $otherId])];
            $client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$other]])
                ->assertError(400, '同じラックは全体で1か所にだけ配置できます');
            $floor = $this->viewOperation($data, $this->find($data['views'], $floorId));
            foreach (['12', true, null] as $invalidX) {
                $bad = $floor;
                $bad['floor_rack_placements'][0]['x'] = $invalidX;
                $client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$bad]])->assertStatus(400);
            }
            $bad = $floor;
            $bad['floor_rack_placements'][0]['rack_view_id'] = $otherId;
            $client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$bad]])->assertStatus(400);
            $missing = $data;
            unset($missing['floor_rack_placements']);
            $client->postJson('/api.php?action=save', $missing)->assertStatus(400);
            $client->postJson('/api.php?action=save', $data)->assertOk();
            $data = $this->load($client);
            $floor = $this->viewOperation($data, $this->find($data['views'], $floorId));
            $missingOperation = $floor;
            unset($missingOperation['floor_rack_placements']);
            $client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$missingOperation]])->assertStatus(400);
            $floor['floor_rack_placements'][0]['x'] = 200;
            $this->save([], [$floor], $client);
            $data = $this->load($client);
            $this->assertSame(200.0, (float)$data['floor_rack_placements'][0]['x']);
            $source = $this->viewOperation($data, $this->find($data['views'], $floorId));
            $target = $this->viewOperation($data, $this->find($data['views'], $otherId));
            $target['floor_rack_placements'] = [array_replace($source['floor_rack_placements'][0], ['floor_view_id' => $otherId])];
            $source['floor_rack_placements'] = [];
            $moved = $this->save([], [$source, $target], $client);
            $this->assertSame($otherId, (int)$moved['floor_rack_placements'][0]['floor_view_id']);
            $data = $this->load($client);
            $source = $this->viewOperation($data, $this->find($data['views'], $otherId));
            $target = $this->viewOperation($data, $this->find($data['views'], $floorId));
            $target['floor_rack_placements'] = [array_replace($source['floor_rack_placements'][0], ['floor_view_id' => $floorId])];
            $source['floor_rack_placements'] = [];
            $this->save([], [$source, $target], $client);
            $copy = $create(990004, 'floor');
            $this->save([], [$copy], $client);
            $this->assertSame(1, count($this->load($client)['floor_rack_placements']));
            $viewer = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($viewer->login('viewer', 'viewer123'));
            $viewer->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$floor]])->assertStatus(403);
            $data = $this->load($client);
            $staleFloor = $this->viewOperation($data, $this->find($data['views'], $floorId));
            $rack = $this->find($data['views'], $rackId);
            $deleted = $this->save([], [['operation' => 'delete', 'id' => $rackId,
                'expected_revision' => (int)$rack['resource_revision']]], $client);
            $this->assertTrue(in_array($floorId, $deleted['affected_view_ids'], true));
            $this->assertSame([], $deleted['floor_rack_placements']);
            $this->assertTrue((int)$this->find($deleted['views'], $floorId)['resource_revision'] > $staleFloor['expected_revision']);
            $client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$staleFloor]])->assertStatus(409);
            $this->assertSame([], $this->load($client)['floor_rack_placements']);
        } finally {
            $server->stop();
        }
    }

    public function testFloorRackPlacementChecksOnlyNewPairsAgainstFinalFloors(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $db = null;
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($client->login('admin', 'admin123'));
            $db = new PDO('sqlite:' . $server->getDbPath());
            $db->exec("INSERT INTO buildings (id, name) VALUES (981001, '本館')");
            $db->exec("INSERT INTO floors (id, building_id, name) VALUES (982001, 981001, '1階'), (982002, 981001, '2階')");
            $create = static fn(int $id, string $type, ?int $floorId): array => [
                'operation' => 'create', 'id' => $id,
                'view' => ['name' => "Placement {$id}", 'view_type' => $type, 'floor_id' => $floorId],
                'placements' => [], 'view_link_routes' => [], 'canvas_notes' => [], 'floor_rack_placements' => [],
                'rack_settings' => $type === 'rack' ? ['view_id' => $id, 'total_u' => 42, 'location' => ''] : null,
                'rack_mounts' => [], 'rack_shelves' => [], 'rack_shelf_devices' => [],
            ];
            $primary = $create(990001, 'floor', 982001);
            $primary['floor_rack_placements'] = [
                ['floor_view_id' => 990001, 'rack_view_id' => 990002, 'x' => 12.5, 'y' => 45],
            ];
            $created = $this->save([], [
                $primary, $create(990002, 'rack', 982001), $create(990003, 'floor', 982001),
                $create(990004, 'floor', null), $create(990005, 'floor', 982002),
            ], $client);
            $ids = $created['id_maps']['views'];
            [$primaryId, $rackId, $alternateId, $unassignedId, $differentId] =
                [$ids[990001], $ids[990002], $ids[990003], $ids[990004], $ids[990005]];
            $db->exec("UPDATE floors SET representative_view_id = {$primaryId} WHERE id = 982001");
            $data = $this->load($client);
            $pair = ['floor_view_id' => $primaryId, 'rack_view_id' => $rackId, 'x' => 12.5, 'y' => 45];
            $this->assertSame([$pair], $data['floor_rack_placements']);
            $operation = fn(array $data, int $id): array => $this->viewOperation($data, $this->find($data['views'], $id));
            $source = $operation($data, $primaryId);
            $source['floor_rack_placements'] = [];
            foreach ([$unassignedId, $differentId] as $targetId) {
                $target = $operation($data, $targetId);
                $target['floor_rack_placements'] = [array_replace($pair, ['floor_view_id' => $targetId])];
                $client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$source, $target]])
                    ->assertError(400, '同じフロアの物理配置図');
                $after = $this->load($client);
                $this->assertSame($data['revision'], $after['revision']);
                $this->assertSame([$pair], $after['floor_rack_placements']);
            }
            $alternate = $operation($data, $alternateId);
            $pair['floor_view_id'] = $alternateId;
            $alternate['floor_rack_placements'] = [$pair];
            $this->save([], [$source, $alternate], $client);

            $data = $this->load($client);
            $rack = $operation($data, $rackId);
            $rack['view']['floor_id'] = 982002;
            $this->save([], [$rack], $client);
            $data = $this->load($client);
            $this->assertSame(982002, $this->find($data['views'], $rackId)['floor_id']);
            $this->assertSame([$pair], $data['floor_rack_placements']);

            $alternate = $operation($data, $alternateId);
            $alternate['view']['floor_id'] = null;
            $this->save([], [$alternate], $client);
            $data = $this->load($client);
            $this->assertSame(null, $this->find($data['views'], $alternateId)['floor_id']);
            $this->assertSame([$pair], $data['floor_rack_placements']);

            $alternate = $operation($data, $alternateId);
            $pair['x'] = -31.5;
            $alternate['floor_rack_placements'] = [$pair];
            $this->save([], [$alternate], $client);
            $data = $this->load($client);
            $this->assertSame([$pair], $data['floor_rack_placements']);

            $rack = $operation($data, $rackId);
            $rack['view']['floor_id'] = 982001;
            $source = $operation($data, $alternateId);
            $source['floor_rack_placements'] = [];
            $primary = $operation($data, $primaryId);
            $pair['floor_view_id'] = $primaryId;
            $primary['floor_rack_placements'] = [$pair];
            $this->save([], [$source, $primary, $rack], $client);
            $this->assertSame([$pair], $this->load($client)['floor_rack_placements']);
        } finally {
            $db = null;
            $server->stop();
        }
    }

    public function testFloorRackMigrationAndFiniteCoordinates(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::configure($db);
        foreach (range(1, 15) as $version) { ('migrateDatabaseToVersion' . $version)($db); }
        $db->exec("INSERT INTO views(id,name,view_type) VALUES (1,'Floor','floor'),(2,'Rack','rack')");
        $before = $db->query('SELECT * FROM views')->fetchAll(PDO::FETCH_ASSOC);
        migrateDatabase($db);
        $columns = implode(',', array_keys($before[0]));
        $this->assertSame($before, $db->query("SELECT $columns FROM views")->fetchAll(PDO::FETCH_ASSOC));
        $this->assertSame([null, null], $db->query('SELECT floor_id FROM views')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([], $db->query('SELECT * FROM floor_rack_placements')->fetchAll());
        foreach ([INF, -INF, NAN] as $x) {
            try {
                \Netarium\Services\Topology\FloorRackPlacement::normalizeRows(
                    [['floor_view_id' => 1, 'rack_view_id' => 2, 'x' => $x, 'y' => 0]], $before);
                $this->fail('非有限の座標を受理しました');
            } catch (\Netarium\Core\ApiException $e) {
                $this->assertTrue(true);
            }
        }
        $db->exec('INSERT INTO floor_rack_placements VALUES (1,2,10,20)');
        $revision = (int)$db->query('SELECT resource_revision FROM views WHERE id=1')->fetchColumn();
        $db->exec('DELETE FROM views WHERE id=2');
        $this->assertSame([], $db->query('SELECT * FROM floor_rack_placements')->fetchAll());
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id=1')->fetchColumn() > $revision);
    }

    public function testShelfFullSaveAllocatesLocalIdsAndRejectsMissingArrays(): void
    {
        $server = new \Netarium\Tests\TestServer();
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($client->login('admin', 'admin123'));
            $created = $this->save([], [[
                'operation' => 'create', 'id' => 990001,
                'view' => ['name' => 'Full-save shelf rack', 'view_type' => 'rack'],
                'placements' => [], 'view_link_routes' => [], 'canvas_notes' => [],
                'rack_settings' => ['view_id' => 990001, 'total_u' => 42, 'location' => ''],
                'rack_mounts' => [], 'rack_shelves' => [], 'rack_shelf_devices' => [],
            ]], $client);
            $rackId = (int)$created['id_maps']['views'][990001];
            $data = $this->load($client);
            $data['rack_shelves'] = [['id' => -3, 'view_id' => $rackId, 'name' => 'Full-save shelf',
                'face' => 'rear', 'start_u' => 4, 'height_u' => 1, 'depth' => 'half']];
            $data['rack_shelf_devices'] = [['device_id' => (int)$data['devices'][0]['id'], 'shelf_id' => -3, 'sort_order' => 0]];
            $saved = $client->postJson('/api.php?action=save', $data)->assertOk()->getJson();
            $shelfId = (int)$saved['id_maps']['rack_shelves']['-3'];
            $this->assertTrue($shelfId > 0);
            $this->assertSame($shelfId, (int)$saved['rack_shelf_devices'][0]['shelf_id']);
            $before = $this->load($client);
            $missing = $before;
            unset($missing['rack_shelves'], $missing['rack_shelf_devices']);
            $client->postJson('/api.php?action=save', $missing)->assertStatus(400);
            $this->assertSame($before['rack_shelves'], $this->load($client)['rack_shelves']);
            $device = $before['devices'][0];
            $this->save([['operation' => 'delete', 'id' => (int)$device['id'],
                'expected_revision' => (int)$device['resource_revision']]], [], $client);
            $after = $this->load($client);
            $this->assertSame([], $after['rack_shelf_devices']);
            $this->assertTrue((int)$this->find($after['views'], $rackId)['resource_revision']
                > (int)$this->find($before['views'], $rackId)['resource_revision']);
        } finally {
            $server->stop();
        }
    }

    public function testShelfMigrationPreservesSchemaFourteenAndDeletionBumpsOwnerRevision(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::configure($db);
        foreach (range(1, 14) as $version) { ('migrateDatabaseToVersion' . $version)($db); }
        $db->exec("INSERT INTO views(id,name,view_type) VALUES (1,'Rack','rack')");
        $db->exec("INSERT INTO devices(id,name) VALUES (1,'Child')");
        $db->exec("INSERT INTO rack_settings VALUES (1,42,'Room')");
        $before = [];
        foreach (['views', 'devices', 'rack_settings', 'resource_sequences', 'app_meta'] as $table) {
            $before[$table] = $db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        }
        migrateDatabase($db);
        foreach ($before as $table => $rows) {
            $where = $table === 'resource_sequences'
                ? " WHERE name IN ('" . implode("','", array_column($rows, 'name')) . "')"
                : ($table === 'app_meta' ? " WHERE meta_key NOT IN ('legacy_hierarchy_migration', 'legacy_link_migration')" : '');
            $columns = $rows === [] ? '*' : implode(',', array_keys($rows[0]));
            $this->assertSame($rows, $db->query("SELECT $columns FROM $table$where ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC));
        }
        $this->assertSame([null], $db->query('SELECT ip_segment_id FROM devices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([null], $db->query('SELECT floor_id FROM devices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([null], $db->query('SELECT floor_id FROM views ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([], $db->query('SELECT * FROM buildings')->fetchAll());
        $this->assertSame([], $db->query('SELECT * FROM floors')->fetchAll());
        $this->assertSame(['buildings' => 0, 'floors' => 0],
            $db->query("SELECT name,value FROM resource_sequences WHERE name IN ('buildings','floors') ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR));
        $this->assertSame(['assigned' => 0, 'explicit' => 0, 'created_buildings' => 0, 'created_floors' => 0,
            'unclassified' => ['empty_legacy_location' => 2]],
            json_decode($db->query("SELECT meta_value FROM app_meta WHERE meta_key='legacy_hierarchy_migration'")->fetchColumn(), true, 512, JSON_THROW_ON_ERROR));
        $db->exec("INSERT INTO rack_shelves VALUES (7,1,'Shelf','front',1,1,'half')");
        $db->exec('INSERT INTO rack_shelf_devices VALUES (1,7,0)');
        $revision = (int)$db->query('SELECT resource_revision FROM views WHERE id=1')->fetchColumn();
        $db->exec('DELETE FROM devices WHERE id=1');
        $this->assertSame([], $db->query('SELECT * FROM rack_shelf_devices')->fetchAll());
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id=1')->fetchColumn() > $revision);
        $db->exec('DELETE FROM rack_shelves');
        $db->beginTransaction();
        $this->assertSame(8, \Netarium\Core\ResourceId::allocate($db, 'rack_shelves'));
        $db->rollBack();
    }

    public function testShelfResourceRoundTripTransferMissingPayloadAndDeletionGuards(): void
    {
        $server = new \Netarium\Tests\TestServer();
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($client->login('admin', 'admin123'));
            $deviceId = (int)$this->load($client)['devices'][0]['id'];
            $create = static fn($id) => ['operation' => 'create', 'id' => $id,
                'view' => ['name' => "Shelf rack $id", 'view_type' => 'rack'],
                'placements' => [], 'view_link_routes' => [], 'canvas_notes' => [],
                'rack_settings' => ['view_id' => $id, 'total_u' => 42, 'location' => ''],
                'rack_mounts' => [], 'rack_shelves' => [], 'rack_shelf_devices' => []];
            $origin = $create(990001);
            $origin['rack_shelves'] = [['id' => -1, 'view_id' => 990001, 'name' => ' Shelf ',
                'face' => 'front', 'start_u' => 2, 'height_u' => 1, 'depth' => 'full']];
            $origin['rack_shelf_devices'] = [['device_id' => $deviceId, 'shelf_id' => -1, 'sort_order' => 0]];
            $created = $this->save([], [$origin, $create(990002)], $client);
            $shelfId = (int)$created['id_maps']['rack_shelves']['-1'];
            $originId = (int)$created['id_maps']['views'][990001];
            $targetId = (int)$created['id_maps']['views'][990002];
            $this->assertTrue($shelfId > 0);
            $data = $this->load($client);
            $this->assertSame('Shelf', $data['rack_shelves'][0]['name']);
            $source = $this->viewOperation($data, $this->find($data['views'], $originId));
            $target = $this->viewOperation($data, $this->find($data['views'], $targetId));
            $missing = $source;
            unset($missing['rack_shelves'], $missing['rack_shelf_devices']);
            $reject = function (array $operations) use ($client, $data): void {
                $client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => $operations])->assertStatus(400);
                $this->assertSame($data['rack_shelves'], $this->load($client)['rack_shelves']);
                $this->assertSame($data['rack_shelf_devices'], $this->load($client)['rack_shelf_devices']);
            };
            $reject([$missing]);
            $remove = $source;
            $remove['rack_shelves'] = [];
            $remove['rack_shelf_devices'] = [];
            $reject([$remove]);
            $target['rack_shelves'] = [array_replace($source['rack_shelves'][0], ['view_id' => $targetId])];
            $target['rack_shelf_devices'] = $source['rack_shelf_devices'];
            $reject([$target]);
            $source['rack_shelves'] = [];
            $source['rack_shelf_devices'] = [];
            $moved = $this->save([], [$source, $target], $client);
            $this->assertSame($shelfId, (int)$moved['rack_shelves'][0]['id']);
            $this->assertSame($targetId, (int)$moved['rack_shelves'][0]['view_id']);
            $this->assertTrue(in_array($deviceId, array_column($moved['devices'], 'id'), true));
            $client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$target]])->assertStatus(409);
            $data = $this->load($client);
            $target = $this->viewOperation($data, $this->find($data['views'], $targetId));
            $target['rack_shelf_devices'] = [];
            $this->save([], [$target], $client);
            $data = $this->load($client);
            $target = $this->viewOperation($data, $this->find($data['views'], $targetId));
            $target['rack_shelves'] = [];
            $this->save([], [$target], $client);
            $this->assertSame([], $this->load($client)['rack_shelves']);
        } finally {
            $server->stop();
        }
    }

    public function testShelvesSharePhysicalOccupancyAndRejectDuplicateMembership(): void
    {
        $views = [['id' => 1, 'view_type' => 'rack']];
        $devices = [['id' => 1], ['id' => 2]];
        $settings = [['view_id' => 1, 'total_u' => 42, 'location' => '']];
        $shelf = ['id' => 1, 'view_id' => 1, 'name' => 'Shelf', 'face' => 'front',
            'start_u' => 2, 'height_u' => 2, 'depth' => 'half'];
        $mount = ['device_id' => 1, 'view_id' => 1, 'face' => 'rear', 'start_u' => 2,
            'height_u' => 1, 'width_slot' => 'right', 'depth' => 'half'];
        $member = ['device_id' => 2, 'shelf_id' => 1, 'sort_order' => 0];
        $validate = static fn($mounts, $shelves, $members) =>
            \Netarium\Services\Topology\RackLayout::validate($settings, $mounts, $views, $devices, $shelves, $members);
        $this->assertSame([$settings, [$mount], [$shelf], [$member]], $validate([$mount], [$shelf], [$member]));
        foreach ([
            [[$mount], [array_replace($shelf, ['depth' => 'full'])], []],
            [[array_replace($mount, ['face' => 'front'])], [$shelf], []],
            [[$mount], [$shelf], [array_replace($member, ['device_id' => 1])]],
            [[], [$shelf], [$member, $member]],
            [[], [$shelf], [$member, array_replace($member, ['device_id' => 1])]],
            [[], [$shelf], [array_replace($member, ['shelf_id' => 99])]],
            [[], [array_replace($shelf, ['face' => 'both'])], []],
            [[], [array_replace($shelf, ['start_u' => 42])], []],
            [[], [$shelf], [array_replace($member, ['sort_order' => -1])]],
        ] as [$mounts, $shelves, $members]) {
            try {
                $validate($mounts, $shelves, $members);
                $this->fail('Invalid shelf configuration accepted');
            } catch (\Netarium\Core\ApiException $e) {
                $this->assertSame(400, $e->getHttpStatus());
            }
        }
    }

    public function testPcCreateUpdateAndRackMountUseExistingDeviceFlow(): void
    {
        $server = new \Netarium\Tests\TestServer();
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($client->login('admin', 'admin123'));
            $created = $this->save([['operation' => 'create', 'id' => 990001,
                'device' => ['name' => 'PC登録', 'type' => 'pc', 'ip' => '']]], [], $client);
            $id = (int)$created['id_maps']['devices'][990001];
            $device = $this->find($this->load($client)['devices'], $id);
            $this->assertSame('pc', $device['type']);
            $this->assertSame('', $device['ip']);
            foreach (['', '192.0.2.31', ''] as $ip) {
                $device['name'] = 'PC更新';
                $device['ip'] = $ip;
                $this->save([$this->deviceOperation($device)], [], $client);
                $device = $this->find($this->load($client)['devices'], $id);
                $this->assertSame('pc', $device['type']);
                $this->assertSame('PC更新', $device['name']);
                $this->assertSame($ip, $device['ip']);
            }
            $rack = $this->save([], [[
                'operation' => 'create', 'id' => 990002,
                'view' => ['name' => 'PCラック', 'view_type' => 'rack'],
                'placements' => [], 'view_link_routes' => [], 'canvas_notes' => [],
                'rack_settings' => ['view_id' => 990002, 'total_u' => 42, 'location' => ''],
                'rack_mounts' => [['device_id' => $id, 'view_id' => 990002, 'face' => 'front',
                    'start_u' => 1, 'height_u' => 1, 'width_slot' => 'full']],
            ]], $client);
            $rackId = (int)$rack['id_maps']['views'][990002];
            $mounts = $this->load($client)['rack_mounts'];
            $this->assertSame(1, count($mounts));
            $this->assertSame($id, (int)$mounts[0]['device_id']);
            $this->assertSame($rackId, (int)$mounts[0]['view_id']);
            $this->assertSame('half', $mounts[0]['depth']);
        } finally {
            $server->stop();
        }
    }


    public function testRackMigrationPreservesVersionElevenDataAndTriggers(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::configure($db);
        foreach (range(1, 11) as $version) {
            ('migrateDatabaseToVersion' . $version)($db);
        }
        $db->exec("INSERT INTO views(id,name) VALUES (1,'Before migration')");
        $db->exec("INSERT INTO devices(id,name) VALUES (1,'Device')");
        $db->exec('INSERT INTO device_placements(id,device_id,view_id,x,y) VALUES (1,1,1,12,34)');
        $db->exec("INSERT INTO canvas_notes(id,view_id,text) VALUES (1,1,'Preserve')");
        $before = [];
        foreach (['views', 'devices', 'device_placements', 'canvas_notes', 'resource_sequences'] as $table) {
            $before[$table] = $db->query("SELECT * FROM {$table}")->fetchAll(PDO::FETCH_ASSOC);
        }
        migrateDatabase($db);
        foreach ($before as $table => $rows) {
            $where = $table === 'resource_sequences'
                ? " WHERE name IN ('" . implode("','", array_column($rows, 'name')) . "')" : '';
            $columns = $rows === [] ? '*' : implode(',', array_keys($rows[0]));
            $this->assertSame($rows, $db->query("SELECT {$columns} FROM {$table}{$where} ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC));
        }
        $this->assertSame([null], $db->query('SELECT ip_segment_id FROM devices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(APP_DATABASE_SCHEMA_VERSION, (int)$db->query('PRAGMA user_version')->fetchColumn());
        $this->assertSame(1, (int)$db->query('PRAGMA foreign_keys')->fetchColumn());
        $this->assertSame([], $db->query('PRAGMA foreign_key_check')->fetchAll());
        $db->exec("INSERT INTO views(id,name,view_type) VALUES (2,'Rack','rack')");
        $db->exec("INSERT INTO rack_settings(view_id,total_u,location) VALUES (2,42,'Room')");
        $db->exec("INSERT INTO rack_mounts(device_id,view_id,face,start_u,height_u,width_slot) VALUES (1,2,'both',1,2,'full')");
        $revision = (int)$db->query('SELECT resource_revision FROM views WHERE id=2')->fetchColumn();
        $db->exec('DELETE FROM devices WHERE id=1');
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM rack_mounts')->fetchColumn());
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id=2')->fetchColumn() > $revision);
        $db->exec("UPDATE canvas_notes SET text='After' WHERE id=1");
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id=1')->fetchColumn() > (int)$before['views'][0]['resource_revision']);
    }

    public function testRackLayoutFaceSlotBoundsAndStrictIntegers(): void
    {
        $views = [['id' => 1, 'view_type' => 'rack'], ['id' => 2, 'view_type' => 'rack']];
        $devices = array_map(static fn($id) => ['id' => $id], range(1, 4));
        $settings = [['view_id' => 1, 'total_u' => 42, 'location' => ''], ['view_id' => 2, 'total_u' => 42, 'location' => '']];
        $mount = static fn($id, $face, $slot, $start = 1, $height = 1) =>
            ['device_id' => $id, 'view_id' => 1, 'face' => $face, 'start_u' => $start, 'height_u' => $height, 'width_slot' => $slot];
        $valid = [$mount(1, 'front', 'left'), $mount(2, 'front', 'right'), $mount(3, 'rear', 'left'), $mount(4, 'both', 'full', 41, 2)];
        $expected = array_map(static fn($row) => $row + ['depth' => 'half'], $valid);
        $this->assertSame([$settings, $expected, [], []], \Netarium\Services\Topology\RackLayout::validate($settings, $valid, $views, $devices));
        $bad = [
            [$valid[0], $mount(2, 'front', 'full')],
            [$valid[0], $mount(2, 'both', 'full')],
            [$mount(1, 'both', 'left')], [$mount(1, 'rear', 'full', 42, 2)],
            [$mount(1, 'front', 'left', 0)], [$mount(1, 'front', 'left', 1.5)],
            [$mount(1, 'front', 'left', '1')], [$mount(1, 'front', 'left', 1, 0)],
            [$mount(99, 'front', 'left')], [$valid[0], array_replace($valid[0], ['view_id' => 2])],
            [array_replace($valid[0], ['view_id' => 99])],
        ];
        foreach ($bad as $rows) {
            try {
                \Netarium\Services\Topology\RackLayout::validate($settings, $rows, $views, $devices);
                $this->fail('Invalid rack layout accepted');
            } catch (\Netarium\Core\ApiException $e) {
                $this->assertTrue(true);
            }
        }
    }

    public function testRackDepthPhysicalSlotsMultiUAndDefaults(): void
    {
        $views = [['id' => 1, 'view_type' => 'rack']];
        $devices = [['id' => 1], ['id' => 2]];
        $settings = [['view_id' => 1, 'total_u' => 42, 'location' => '']];
        $base = ['device_id' => 1, 'view_id' => 1, 'face' => 'front', 'width_slot' => 'left',
            'start_u' => 2, 'height_u' => 3];
        $other = array_replace($base, ['device_id' => 2, 'face' => 'rear']);
        $validate = static fn($rows) => \Netarium\Services\Topology\RackLayout::validate($settings, $rows, $views, $devices);
        $this->assertSame('half', $validate([$base, $other])[1][0]['depth']);
        foreach (['front', 'rear'] as $face) {
            $full = array_replace($base, ['face' => $face, 'depth' => 'full']);
            $opposite = array_replace($other, ['face' => $face === 'front' ? 'rear' : 'front', 'start_u' => 4, 'height_u' => 1]);
            foreach (['left', 'full'] as $slot) {
                foreach ([[$full, array_replace($opposite, ['width_slot' => $slot])],
                    [array_replace($opposite, ['width_slot' => $slot]), $full]] as $rows) {
                    try {
                        $validate($rows);
                        $this->fail('Full-depth physical overlap accepted');
                    } catch (\Netarium\Core\ApiException $e) {
                        $this->assertSame(400, $e->getHttpStatus());
                    }
                }
            }
            $right = array_replace($opposite, ['width_slot' => 'right', 'depth' => 'half']);
            $above = array_replace($opposite, ['start_u' => 5, 'depth' => 'half']);
            $this->assertTrue([$full, $right] == $validate([$full, $right])[1], 'Opposite physical half remains usable');
            $this->assertTrue([$full, $above] == $validate([$full, $above])[1], 'First U above the full-depth range remains usable');
            try {
                $validate([array_replace($full, ['width_slot' => 'full']), array_replace($opposite, ['width_slot' => 'right'])]);
                $this->fail('Full-width depth overlap accepted');
            } catch (\Netarium\Core\ApiException $e) {
                $this->assertSame(400, $e->getHttpStatus());
            }
        }
        foreach ([null, '', 'quarter', 1, false] as $depth) {
            try {
                $validate([array_replace($base, ['depth' => $depth])]);
                $this->fail('Invalid depth accepted');
            } catch (\Netarium\Core\ApiException $e) {
                $this->assertSame(400, $e->getHttpStatus());
            }
        }
    }

    public function testRackDepthMigrationPreservesDevelopmentSchemasAndRevisions(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        foreach ([12, 13] as $sourceVersion) {
            $db = new PDO('sqlite::memory:');
            \Netarium\Core\Database::configure($db);
            foreach (range(1, $sourceVersion) as $version) {
                ('migrateDatabaseToVersion' . $version)($db);
            }
            $db->exec("INSERT INTO views(id,name,view_type,memo) VALUES (1,'Legacy rack','rack','rack memo')");
            $db->exec("INSERT INTO devices(id,name) VALUES (1,'Legacy device')");
            $db->exec("INSERT INTO rack_settings VALUES (1,42,'room')");
            $db->exec("INSERT INTO rack_mounts VALUES (1,1,'rear',2,3,'left')");
            $db->exec("INSERT INTO canvas_notes(id,view_id,text) VALUES (1,1,'existing note')");
            $before = [];
            foreach (['views', 'devices', 'rack_settings', 'rack_mounts', 'canvas_notes', 'resource_sequences', 'app_meta'] as $table) {
                $before[$table] = $db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
            }
            migrateDatabase($db);
            foreach ($before as $table => $rows) {
                if ($table === 'rack_mounts') {
                    $rows = array_map(static fn($row) => $row + ['depth' => 'half'], $rows);
                }
                $where = $table === 'resource_sequences'
                    ? " WHERE name IN ('" . implode("','", array_column($rows, 'name')) . "')"
                    : ($table === 'app_meta' ? " WHERE meta_key NOT IN ('legacy_hierarchy_migration', 'legacy_link_migration')" : '');
                $columns = $rows === [] ? '*' : implode(',', array_keys($rows[0]));
                $this->assertSame($rows, $db->query("SELECT $columns FROM $table$where ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC));
            }
            $this->assertSame([null], $db->query('SELECT ip_segment_id FROM devices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame([null], $db->query('SELECT floor_id FROM devices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame([null], $db->query('SELECT floor_id FROM views ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame([], $db->query('SELECT * FROM buildings')->fetchAll());
            $this->assertSame([], $db->query('SELECT * FROM floors')->fetchAll());
            $this->assertSame(['buildings' => 0, 'floors' => 0],
                $db->query("SELECT name,value FROM resource_sequences WHERE name IN ('buildings','floors') ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR));
            $this->assertSame(['assigned' => 0, 'explicit' => 0, 'created_buildings' => 0, 'created_floors' => 0,
                'unclassified' => ['empty_legacy_location' => 2]],
                json_decode($db->query("SELECT meta_value FROM app_meta WHERE meta_key='legacy_hierarchy_migration'")->fetchColumn(), true, 512, JSON_THROW_ON_ERROR));
            $this->assertSame(APP_DATABASE_SCHEMA_VERSION, (int)$db->query('PRAGMA user_version')->fetchColumn());
            $this->assertSame([], $db->query('PRAGMA foreign_key_check')->fetchAll());
            $revision = (int)$db->query('SELECT resource_revision FROM views WHERE id=1')->fetchColumn();
            $db->exec("UPDATE rack_mounts SET depth='full' WHERE device_id=1");
            $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id=1')->fetchColumn() > $revision);
            try {
                $db->exec("UPDATE rack_mounts SET depth='invalid'");
                $this->fail('Depth CHECK missing');
            } catch (\PDOException $e) {
                $this->assertSame('23000', $e->getCode());
            }
            try {
                $db->exec("UPDATE rack_mounts SET face='both',width_slot='left'");
                $this->fail('Historical both/full CHECK lost');
            } catch (\PDOException $e) {
                $this->assertSame('23000', $e->getCode());
            }
        }
    }

    public function testRackSaveLoadTransferConflictsAndNonDestructiveFailures(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $create = static fn($id) => ['operation' => 'create', 'id' => $id,
                'view' => ['name' => "Rack-$id", 'view_type' => 'rack'],
                'placements' => [], 'view_link_routes' => [], 'canvas_notes' => [],
                'rack_settings' => ['view_id' => $id, 'total_u' => 42, 'location' => 'Room'],
                'rack_mounts' => []];
            $created = $this->save([], [$create(990001), $create(990002)]);
            $originId = (int)$created['id_maps']['views'][990001];
            $targetId = (int)$created['id_maps']['views'][990002];
            $data = $this->load();
            $device = $data['devices'][0];
            $deviceId = (int)$device['id'];
            $mount = ['device_id' => $deviceId, 'view_id' => $originId, 'face' => 'rear',
                'start_u' => 40, 'height_u' => 2, 'width_slot' => 'left', 'depth' => 'full'];
            $origin = $this->viewOperation($data, $this->find($data['views'], $originId));
            $origin['rack_mounts'] = [$mount];
            $this->save([], [$origin]);
            $data = $this->load();
            $this->assertSame([$mount], $data['rack_mounts']);
            $origin = $this->viewOperation($data, $this->find($data['views'], $originId));
            $target = $this->viewOperation($data, $this->find($data['views'], $targetId));
            $badOperations = [];
            $shrink = $origin;
            $shrink['rack_settings']['total_u'] = 40;
            $badOperations[] = [$shrink];
            $oldClient = $origin;
            unset($oldClient['rack_settings'], $oldClient['rack_mounts']);
            $badOperations[] = [$oldClient];
            $convert = $origin;
            $convert['view']['view_type'] = 'topology';
            $convert['rack_settings'] = null;
            $convert['rack_mounts'] = [];
            $badOperations[] = [$convert];
            $badOperations[] = [['operation' => 'delete', 'id' => $originId, 'expected_revision' => $origin['expected_revision']]];
            $target['rack_mounts'] = [array_replace($mount, ['view_id' => $targetId])];
            $badOperations[] = [$target];
            $xy = $origin;
            $xy['placements'] = [['id' => 990001, 'device_id' => $deviceId, 'view_id' => $originId, 'x' => 1, 'y' => 2]];
            $badOperations[] = [$xy];
            foreach ([null, 'invalid'] as $depth) {
                $invalidDepth = $origin;
                $invalidDepth['rack_mounts'][0]['depth'] = $depth;
                $badOperations[] = [$invalidDepth];
            }
            $opposite = $origin;
            $secondDeviceId = (int)$data['devices'][1]['id'];
            $opposite['rack_mounts'][] = array_replace($mount, [
                'device_id' => $secondDeviceId, 'face' => 'front', 'depth' => 'half',
                'start_u' => 41, 'height_u' => 1,
            ]);
            $badOperations[] = [$opposite];
            foreach ($badOperations as $operations) {
                $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => $operations])->assertStatus(400);
                $this->assertSame($data, $this->load());
            }
            $oldWhole = $data;
            unset($oldWhole['rack_settings'], $oldWhole['rack_mounts']);
            $this->client->postJson('/api.php?action=save', $oldWhole)->assertStatus(400);
            $this->assertSame($data, $this->load());
            $origin['rack_mounts'] = [];
            $staleTarget = $target;
            $staleTarget['expected_revision']--;
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$origin, $staleTarget]])->assertStatus(409);
            $this->assertSame($data, $this->load());
            $moved = $this->save([], [$origin, $target]);
            $this->assertSame([array_replace($mount, ['view_id' => $targetId])], $moved['rack_mounts']);
            foreach ([$originId, $targetId] as $rackId) {
                $beforeView = $this->find($data['views'], $rackId);
                $this->assertTrue((int)$this->find($moved['views'], $rackId)['resource_revision'] > (int)$beforeView['resource_revision']);
            }
            $data = $this->load();
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$origin, $target]])->assertStatus(409);
            $this->assertSame($data, $this->load());
            $normal = array_values(array_filter($data['views'], static fn($v) => $v['view_type'] !== 'rack'))[0];
            $this->save([], [$this->viewOperation($data, $normal)]);
            $device = $this->find($this->load()['devices'], $deviceId);
            $device['memo'] = 'Keep rack mount';
            $this->save([$this->deviceOperation($device)]);
            $data = $this->load();
            $this->assertSame([array_replace($mount, ['view_id' => $targetId])], $data['rack_mounts']);
            $whole = $this->client->postJson('/api.php?action=save', $data)->assertOk()->getJson();
            $this->assertSame($data['rack_settings'], $whole['rack_settings']);
            $this->assertSame($data['rack_mounts'], $whole['rack_mounts']);
            $device = $this->find($whole['devices'], $deviceId);
            $targetBefore = $this->find($whole['views'], $targetId);
            $deleted = $this->save([$this->deviceOperation($device, 'delete')]);
            $this->assertSame([], $deleted['rack_mounts']);
            $this->assertTrue((int)$this->find($deleted['views'], $targetId)['resource_revision'] > (int)$targetBefore['resource_revision']);
        } finally {
            $this->client = $originalClient;
            $server->stop();
        }
    }

    public function testRackCanvasNotesSaveCloneConflictsAndDelete(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $created = $this->save([], [[
                'operation' => 'create', 'id' => 990001,
                'view' => ['name' => 'Rack notes', 'view_type' => 'rack'],
                'placements' => [], 'view_link_routes' => [], 'rack_mounts' => [],
                'rack_settings' => ['view_id' => 990001, 'total_u' => 42, 'location' => 'Room'],
                'canvas_notes' => [['id' => 990002, 'view_id' => 990001, 'text' => " ラック\n<b>注釈</b> ",
                    'x' => 12.5, 'y' => 22, 'width' => 360, 'height' => 180,
                    'background_color' => '#fff3b0', 'background_opacity' => 0.4,
                    'text_color' => '#abcdef', 'font_size' => 24]],
            ]]);
            $viewId = (int)$created['id_maps']['views'][990001];
            $noteId = (int)$created['id_maps']['canvas_notes'][990002];
            $note = $this->find($created['canvas_notes'], $noteId);
            $this->assertNotSame(990002, $noteId);
            $this->assertSame($viewId, (int)$note['view_id']);
            $this->assertSame(" ラック\n<b>注釈</b> ", $note['text']);
            $this->assertSame('#ABCDEF', $note['text_color']);
            $data = $this->load();
            $this->assertSame($note, $this->find($data['canvas_notes'], $noteId));
            $staleWhole = $data;
            $stale = $this->viewOperation($data, $this->find($data['views'], $viewId));
            $update = $stale;
            $update['canvas_notes'][0]['text'] = '更新済み';
            $updated = $this->save([], [$update]);
            $this->assertSame($noteId, (int)$updated['canvas_notes'][0]['id']);
            $this->assertTrue((int)$updated['views'][0]['resource_revision'] > $stale['expected_revision']);
            $latest = $this->load();
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$stale]])->assertStatus(409);
            $this->client->postJson('/api.php?action=save', $staleWhole)->assertStatus(409);
            $this->assertSame($latest, $this->load());
            $operation = $this->viewOperation($latest, $this->find($latest['views'], $viewId));
            $invalid = $operation;
            $invalid['canvas_notes'][0]['width'] = 119;
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$invalid]])->assertStatus(400);
            $this->assertSame($latest, $this->load());

            // 複製元の実IDが送られても、別ビューの注釈は新規採番して独立させる。
            $clone = $operation;
            $clone['operation'] = 'create';
            $clone['id'] = 990003;
            unset($clone['expected_revision']);
            $clone['view']['name'] = 'Rack notes copy';
            $clone['rack_settings']['view_id'] = 990003;
            $clone['canvas_notes'][0]['view_id'] = 990003;
            $copy = $this->save([], [$clone]);
            $copyId = (int)$copy['id_maps']['views'][990003];
            $copyNoteId = (int)$copy['id_maps']['canvas_notes'][$noteId];
            $this->assertNotSame($noteId, $copyNoteId);
            $this->assertSame(array_replace($operation['canvas_notes'][0], ['id' => $copyNoteId, 'view_id' => $copyId]),
                $this->find($copy['canvas_notes'], $copyNoteId));
            $data = $this->load();
            $normal = array_values(array_filter($data['views'], static fn($v) => $v['view_type'] !== 'rack'))[0];
            $this->save([], [$this->viewOperation($data, $normal)]);
            $data = $this->load();
            $data['canvas_notes'][] = ['id' => 990004, 'view_id' => $viewId, 'text' => '全体保存の注釈'];
            $whole = $this->client->postJson('/api.php?action=save', $data)->assertOk()->getJson();
            $wholeNoteId = (int)$whole['id_maps']['canvas_notes'][990004];
            $this->assertNotSame(990004, $wholeNoteId);
            $this->assertSame('全体保存の注釈', $this->find($whole['canvas_notes'], $wholeNoteId)['text']);
            $this->assertSame($whole['canvas_notes'], $this->load()['canvas_notes']);
            $operation = $this->viewOperation($whole, $this->find($whole['views'], $viewId));
            $operation['canvas_notes'] = [];
            $this->save([], [$operation]);
            $data = $this->load();
            $this->assertSame([], array_values(array_filter($data['canvas_notes'], static fn($n) => (int)$n['view_id'] === $viewId)));
            $this->assertSame('更新済み', $this->find($data['canvas_notes'], $copyNoteId)['text']);
            $this->save([], [['operation' => 'delete', 'id' => $copyId,
                'expected_revision' => (int)$this->find($data['views'], $copyId)['resource_revision']]]);
            $this->assertSame([], array_values(array_filter($this->load()['canvas_notes'], static fn($n) => (int)$n['view_id'] === $copyId)));
        } finally {
            $this->client = $originalClient;
            $server->stop();
        }
    }

    public function testConcurrentViewCreationPreservesRackWithCollidingTemporaryId(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $other = $this->secondClient();
            $snapshot = $this->load($other);
            $localId = max(array_column($snapshot['views'], 'id')) + 1;
            $rack = [
                'operation' => 'create', 'id' => $localId,
                'view' => ['name' => 'Concurrent Rack', 'view_type' => 'rack'],
                'placements' => [], 'view_link_routes' => [], 'canvas_notes' => [],
                'rack_settings' => ['view_id' => $localId, 'total_u' => 42, 'location' => 'Room'],
                'rack_mounts' => [['device_id' => 1, 'view_id' => $localId, 'face' => 'rear',
                    'start_u' => 2, 'height_u' => 2, 'width_slot' => 'left']],
            ];
            $created = $this->save([], [$rack]);
            $rackId = (int)$created['id_maps']['views'][$localId];
            $this->assertSame($localId, $rackId);
            $before = $this->load();
            $normal = ['operation' => 'create', 'id' => $localId,
                'view' => ['name' => 'Independent View', 'view_type' => 'topology'],
                'placements' => [['id' => 900001, 'view_id' => $localId, 'device_id' => 2, 'x' => 10, 'y' => 20]],
                'view_link_routes' => [], 'canvas_notes' => []];
            $saved = $this->save([], [$normal], $other);
            $normalId = (int)$saved['id_maps']['views'][$localId];
            $this->assertNotSame($rackId, $normalId);
            $after = $this->load($other);
            $this->assertSame($before['rack_settings'], $after['rack_settings']);
            $this->assertSame($before['rack_mounts'], $after['rack_mounts']);
            $this->assertSame($this->find($before['views'], $rackId), $this->find($after['views'], $rackId));
            $placement = array_values(array_filter($after['placements'], static fn($row) => $row['view_id'] === $normalId));
            $this->assertSame(2, $placement[0]['device_id']);
        } finally {
            $this->client = $originalClient;
            $server->stop();
        }
    }

    public function testUnsafeIdsAndExhaustionPreserveResourceState(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        $db = null;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $db = new PDO('sqlite:' . $server->getDbPath());
            $before = $this->load();
            foreach (['9007199254740992', '9007199254740993', '999999999999999999999999999999', 1.5] as $id) {
                $this->client->postJson('/api.php?action=save_resources', [
                    'devices' => [['operation' => 'create', 'id' => $id,
                        'device' => ['name' => 'Unsafe ID', 'type' => 'switch']]],
                    'views' => [],
                ])->assertStatus(400);
                $this->assertSame($before, $this->load());
            }
            $db->exec("UPDATE resource_sequences SET value = 9007199254740990 WHERE name = 'devices'");
            $created = $this->save([['operation' => 'create', 'id' => 980001,
                'device' => ['name' => 'Last safe resource ID', 'type' => 'switch']]]);
            $this->assertSame(9007199254740991, $created['id_maps']['devices'][980001]);
            $before = $this->load();
            $sequences = $db->query('SELECT * FROM resource_sequences ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
            $exhaustedRes = $this->client->postJson('/api.php?action=save_resources', [
                'devices' => [['operation' => 'create', 'id' => 980002,
                    'device' => ['name' => 'Exhausted ID', 'type' => 'switch']]],
                'views' => [],
            ])->assertStatus(409)->getJson();
            $this->assertSame('id_exhausted', $exhaustedRes['details']['reason'] ?? null);
            $this->assertSame('devices', $exhaustedRes['details']['resource'] ?? null);
            $this->assertSame($before, $this->load());
            $this->assertSame($sequences, $db->query('SELECT * FROM resource_sequences ORDER BY name')->fetchAll(PDO::FETCH_ASSOC));
        } finally {
            $db = null;
            $this->client = $originalClient;
            $server->stop();
        }
    }
    public function testDifferentDevicesSaveAndStaleSameDeviceIsRejected(): void
    {
        $other = $this->secondClient();
        $a = $this->load();
        $b = $this->load($other);
        $first = $a['devices'][0];
        $second = $b['devices'][1];
        $first['memo'] = '利用者Aの変更';
        $second['memo'] = '利用者Bの変更';
        $savedA = $this->save([$this->deviceOperation($first)]);
        $savedB = $this->save([$this->deviceOperation($second)], [], $other);
        $this->assertTrue((int)$savedB['revision'] > (int)$savedA['revision']);
        $current = $this->load();
        $this->assertSame($first['memo'], $this->find($current['devices'], (int)$first['id'])['memo']);
        $this->assertSame($second['memo'], $this->find($current['devices'], (int)$second['id'])['memo']);
        $stale = $this->find($b['devices'], (int)$first['id']);
        $stale['memo'] = '古い画面の上書き';
        $other->postJson('/api.php?action=save_resources', ['devices' => [$this->deviceOperation($stale)], 'views' => []])->assertStatus(409);
        $this->assertSame($first['memo'], $this->find($this->load()['devices'], (int)$first['id'])['memo']);
        $this->assertTrue((int)$this->find($current['devices'], (int)$first['id'])['resource_revision'] > (int)$first['resource_revision']);
    }

    public function testDifferentViewsSaveAndStaleSameViewIsRejected(): void
    {
        $other = $this->secondClient();
        $data = $this->load();
        $viewA = $data['views'][0];
        $viewB = $data['views'][1];
        $viewA['memo'] = 'ビューA変更';
        $viewB['memo'] = 'ビューB変更';
        $operationA = $this->viewOperation($data, $viewA);
        if ($operationA['placements'] !== []) {
            $operationA['placements'][0]['x'] = 321;
        }
        $this->save([], [$operationA]);
        $this->save([], [$this->viewOperation($data, $viewB)], $other);
        $current = $this->load();
        $this->assertSame($viewA['memo'], $this->find($current['views'], (int)$viewA['id'])['memo']);
        $this->assertSame($viewB['memo'], $this->find($current['views'], (int)$viewB['id'])['memo']);
        if ($operationA['placements'] !== []) {
            $p = $operationA['placements'][0];
            $matches = array_values(array_filter($current['placements'], static fn($row) => (int)$row['device_id'] === (int)$p['device_id'] && (int)$row['view_id'] === (int)$viewA['id']));
            $this->assertSame(321.0, (float)$matches[0]['x']);
        }
        $other->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$operationA]])->assertStatus(409);
        $this->assertTrue((int)$this->find($current['views'], (int)$viewA['id'])['resource_revision'] > (int)$viewA['resource_revision']);
    }

    public function testPendingLikeViewNamesAllowMemoAndPlacementUpdates(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        $db = null;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $data = $this->load();
            $view = $data['views'][0];
            $creates = [];
            foreach (['__pending_' . $view['id'], '__PENDING_2', '__pending_3'] as $offset => $name) {
                $id = 970001 + $offset;
                $creates[] = ['operation' => 'create', 'id' => $id,
                    'view' => ['id' => $id, 'name' => $name, 'view_type' => 'topology'],
                    'placements' => [], 'view_link_routes' => [], 'canvas_notes' => []];
            }
            $this->save([], $creates);
            $before = $this->load();
            $view = $this->find($before['views'], (int)$view['id']);
            $view['memo'] = '内部仮名に似たビューがあっても保存する';
            $this->save([], [$this->viewOperation($before, $view)]);
            $afterMemo = $this->load();
            $savedView = $this->find($afterMemo['views'], (int)$view['id']);
            $this->assertSame($view['memo'], $savedView['memo']);
            $this->assertSame($view['name'], $savedView['name']);
            $this->assertTrue((int)$savedView['resource_revision'] > (int)$view['resource_revision']);
            $this->assertSame((int)$before['revision'] + 1, (int)$afterMemo['revision']);
            $this->assertSame($before['placements'], $afterMemo['placements']);

            $operation = $this->viewOperation($afterMemo, $savedView);
            $placement = $operation['placements'][0];
            $operation['placements'][0]['x'] = 321;
            $operation['placements'][0]['y'] = 654;
            $this->save([], [$operation]);
            $afterPlacement = $this->load();
            $savedPlacement = $this->find($afterPlacement['placements'], (int)$placement['id']);
            $this->assertSame(321.0, (float)$savedPlacement['x']);
            $this->assertSame(654.0, (float)$savedPlacement['y']);
            $this->assertSame($view['memo'], $this->find($afterPlacement['views'], (int)$view['id'])['memo']);
            $this->assertSame((int)$afterMemo['revision'] + 1, (int)$afterPlacement['revision']);
            foreach ($before['views'] as $otherView) {
                if ((int)$otherView['id'] !== (int)$view['id']) {
                    $this->assertSame($otherView, $this->find($afterMemo['views'], (int)$otherView['id']));
                    $this->assertSame($otherView, $this->find($afterPlacement['views'], (int)$otherView['id']));
                }
            }
            foreach ($before['placements'] as $otherPlacement) {
                if ((int)$otherPlacement['id'] !== (int)$placement['id']) {
                    $this->assertSame($otherPlacement, $this->find($afterPlacement['placements'], (int)$otherPlacement['id']));
                }
            }
            foreach (['devices', 'links', 'canvas_notes', 'monitor_revision'] as $key) {
                $this->assertSame($before[$key], $afterMemo[$key]);
                $this->assertSame($before[$key], $afterPlacement[$key]);
            }
            $db = new PDO('sqlite:' . $server->getDbPath());
            $this->assertSame([], $db->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
        } finally {
            $db = null;
            $this->client = $originalClient;
            $server->stop();
        }
    }

    public function testViewNameSwapsAvoidExistingAndFinalPendingLikeNames(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $data = $this->load();
            [$first, $second] = $data['views'];
            [$first['name'], $second['name']] = [$second['name'], $first['name']];
            $this->save([], [$this->viewOperation($data, $first), $this->viewOperation($data, $second)]);
            $swapped = $this->load();
            $this->assertSame($first['name'], $this->find($swapped['views'], (int)$first['id'])['name']);
            $this->assertSame($second['name'], $this->find($swapped['views'], (int)$second['id'])['name']);

            $first = $this->find($swapped['views'], (int)$first['id']);
            $second = $this->find($swapped['views'], (int)$second['id']);
            $second['name'] = $first['name'];
            $first['name'] = '__pending_2';
            // 作成を先に書き込んでも、正規化後の最終名と仮名が衝突しない。
            $created = $this->save([], [
                ['operation' => 'create', 'id' => 970001,
                    'view' => ['id' => 970001, 'name' => '  __PENDING_1  ', 'view_type' => 'topology'],
                    'placements' => [], 'view_link_routes' => [], 'canvas_notes' => []],
                $this->viewOperation($swapped, $first), $this->viewOperation($swapped, $second),
            ]);
            $current = $this->load();
            $thirdId = (int)$created['id_maps']['views'][970001];
            $this->assertSame('__PENDING_1', $this->find($current['views'], $thirdId)['name']);
            $this->assertSame('__pending_2', $this->find($current['views'], (int)$first['id'])['name']);
            $this->assertSame($second['name'], $this->find($current['views'], (int)$second['id'])['name']);

            $cycle = [$this->find($current['views'], (int)$first['id']),
                $this->find($current['views'], (int)$second['id']), $this->find($current['views'], $thirdId)];
            $names = array_column($cycle, 'name');
            $operations = [];
            foreach ($cycle as $index => $view) {
                $view['name'] = $names[($index + 1) % 3];
                $operations[] = $this->viewOperation($current, $view);
            }
            $this->save([], $operations);
            $rotated = $this->load();
            foreach ($operations as $operation) {
                $saved = $this->find($rotated['views'], $operation['id']);
                $this->assertSame($operation['view']['name'], $saved['name']);
                $this->assertTrue((int)$saved['resource_revision'] > $operation['expected_revision']);
            }
            foreach (['devices', 'placements', 'links', 'canvas_notes', 'monitor_revision'] as $key) {
                $this->assertSame($data[$key], $rotated[$key]);
            }
        } finally {
            $this->client = $originalClient;
            $server->stop();
        }
    }

    public function testFailureAfterViewRenamesRollsBackEntireBatch(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        $db = null;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $before = $this->load();
            $db = new PDO('sqlite:' . $server->getDbPath());
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $sequences = $db->query('SELECT * FROM resource_sequences ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
            [$first, $second] = $before['views'];
            [$first['name'], $second['name']] = [$second['name'], $first['name']];
            $device = $before['devices'][0];
            $device['memo'] = 'ビュー書込み失敗で機器も戻す';
            $operations = [
                ['operation' => 'create', 'id' => 970001,
                    'view' => ['id' => 970001, 'name' => '__pending_1', 'view_type' => 'topology'],
                    'placements' => [], 'view_link_routes' => [], 'canvas_notes' => []],
                $this->viewOperation($before, $first), $this->viewOperation($before, $second),
            ];
            // 名前の退避・確定と既存配置の削除が済んだ後に失敗させる。
            $db->exec("CREATE TRIGGER fail_placement_insert BEFORE INSERT ON device_placements
                BEGIN SELECT RAISE(ABORT, 'injected placement failure'); END");
            $this->client->postJson('/api.php?action=save_resources', [
                'devices' => [$this->deviceOperation($device)], 'views' => $operations,
            ])->assertStatus(500);
            $this->assertSame($before, $this->load());
            $this->assertSame($sequences, $db->query('SELECT * FROM resource_sequences ORDER BY name')->fetchAll(PDO::FETCH_ASSOC));
            $this->assertSame([], $db->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
            $db->exec('DROP TRIGGER fail_placement_insert');
            $this->save([$this->deviceOperation($device)], $operations);
            $after = $this->load();
            $this->assertSame($device['memo'], $this->find($after['devices'], (int)$device['id'])['memo']);
            $this->assertSame($first['name'], $this->find($after['views'], (int)$first['id'])['name']);
            $this->assertSame($second['name'], $this->find($after['views'], (int)$second['id'])['name']);
            $this->assertSame($before['placements'], $after['placements']);
            $this->assertSame($before['links'], $after['links']);
        } finally {
            $db = null;
            $this->client = $originalClient;
            $server->stop();
        }
    }

    public function testConflictingBatchRollsBackOtherResourceChanges(): void
    {
        $data = $this->load();
        $first = $data['devices'][0];
        $second = $data['devices'][1];
        $updated = $first;
        $updated['memo'] = '先に確定';
        $this->save([$this->deviceOperation($updated)]);
        $second['memo'] = '失敗するtransactionの変更';
        $response = $this->client->postJson('/api.php?action=save_resources', [
            'devices' => [$this->deviceOperation($second), $this->deviceOperation($first)], 'views' => [],
        ])->assertStatus(409)->getJson();
        $this->assertSame([['kind' => 'devices', 'id' => (int)$first['id'], 'name' => $first['name']]], $response['details']['conflicts']);
        $this->assertSame($data['devices'][1]['memo'], $this->find($this->load()['devices'], (int)$second['id'])['memo']);
    }

    public function testConflictDetailsIncludeAllStaleResourcesAndIndependentRetrySucceeds(): void
    {
        $data = $this->load();
        $device = $data['devices'][0];
        $view = $data['views'][0];
        $updatedDevice = $device;
        $updatedDevice['memo'] = '競合する機器の最新値';
        $updatedView = $view;
        $updatedView['memo'] = '競合するビューの最新値';
        $this->save([$this->deviceOperation($updatedDevice)], [$this->viewOperation($data, $updatedView)]);
        $independent = $data['devices'][1];
        $independent['memo'] = '独立して再試行する値';
        $response = $this->client->postJson('/api.php?action=save_resources', [
            'devices' => [$this->deviceOperation($independent), $this->deviceOperation($device)],
            'views' => [$this->viewOperation($data, $view)],
        ])->assertStatus(409)->getJson();
        $this->assertSame([
            ['kind' => 'devices', 'id' => (int)$device['id'], 'name' => $device['name']],
            ['kind' => 'views', 'id' => (int)$view['id'], 'name' => $view['name']],
        ], $response['details']['conflicts']);
        $afterRollback = $this->load();
        $this->assertSame($data['devices'][1]['memo'], $this->find($afterRollback['devices'], (int)$independent['id'])['memo']);
        $this->save([$this->deviceOperation($independent)]);
        $current = $this->load();
        $this->assertSame($independent['memo'], $this->find($current['devices'], (int)$independent['id'])['memo']);
        $this->assertSame($updatedDevice['memo'], $this->find($current['devices'], (int)$device['id'])['memo']);
        $this->assertSame($updatedView['memo'], $this->find($current['views'], (int)$view['id'])['memo']);
    }

    public function testServerMapsConcurrentCreationIdsAndRelatedReferences(): void
    {
        $other = $this->secondClient();
        $make = static fn(string $name): array => ['operation' => 'create', 'id' => 900001,
            'device' => ['id' => 900001, 'name' => $name, 'type' => 'switch', 'ip' => '']];
        $view = ['operation' => 'create', 'id' => 900001,
            'view' => ['id' => 900001, 'name' => '採番確認ビュー', 'view_type' => 'topology'],
            'placements' => [['id' => 900001, 'device_id' => 900001, 'view_id' => 900001, 'x' => 10, 'y' => 20]], 'view_link_routes' => [], 'canvas_notes' => []];
        $a = $this->save([$make('採番確認A')], [$view]);
        $b = $this->save([$make('採番確認B')], [], $other);
        $idA = (int)$a['id_maps']['devices'][900001];
        $idB = (int)$b['id_maps']['devices'][900001];
        $viewId = (int)$a['id_maps']['views'][900001];
        $this->assertNotSame($idA, $idB);
        $this->assertSame($idA, (int)$a['placements'][0]['device_id']);
        $this->assertSame($viewId, (int)$a['placements'][0]['view_id']);
        $this->assertSame('採番確認A', $this->find($this->load()['devices'], $idA)['name']);
        $this->assertSame('採番確認B', $this->find($this->load()['devices'], $idB)['name']);
        $this->save([$this->deviceOperation($this->find($this->load()['devices'], $idB), 'delete')]);
        $c = $this->save([$make('採番確認C')]);
        $this->assertTrue((int)$c['id_maps']['devices'][900001] > $idB, '削除したIDを再利用しない');
        $latest = $this->load();
        $this->save([$this->deviceOperation($this->find($latest['devices'], $idA), 'delete'),
            $this->deviceOperation($this->find($latest['devices'], (int)$c['id_maps']['devices'][900001]), 'delete')],
            [['operation' => 'delete', 'id' => $viewId, 'expected_revision' => (int)$this->find($latest['views'], $viewId)['resource_revision']]]);
    }

    public function testDeviceDeletionInvalidatesAffectedViewsAndRemovesRelationships(): void
    {
        $data = $this->load();
        $placement = $data['placements'][0];
        $deviceId = (int)$placement['device_id'];
        $view = $this->find($data['views'], (int)$placement['view_id']);
        $this->save([$this->deviceOperation($this->find($data['devices'], $deviceId), 'delete')]);
        $latest = $this->load();
        foreach ($latest['placements'] as $row) {
            $this->assertNotSame($deviceId, (int)$row['device_id']);
        }
        foreach ($latest['links'] as $row) {
            $this->assertNotSame($deviceId, (int)$row['from_id']);
            $this->assertNotSame($deviceId, (int)$row['to_id']);
        }
        $this->assertTrue((int)$this->find($latest['views'], (int)$view['id'])['resource_revision'] > (int)$view['resource_revision']);
        $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$this->viewOperation($data, $view)]])->assertStatus(409);
    }

    public function testWholeSaveInvalidatesOldResourceRevisions(): void
    {
        $data = $this->load();
        $snapshot = array_intersect_key($data, array_flip(['revision', 'views', 'devices', 'placements', 'links', 'canvas_notes']));
        $snapshot['devices'][0]['memo'] = '全体操作による更新';
        $snapshot['views'][0]['memo'] = '全体操作によるビュー更新';
        $this->client->postJson('/api.php?action=save', $snapshot)->assertOk();
        $this->client->postJson('/api.php?action=save_resources', ['devices' => [$this->deviceOperation($data['devices'][0])], 'views' => []])->assertStatus(409);
        $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$this->viewOperation($data, $data['views'][0])]])->assertStatus(409);
        $this->assertSame('全体操作による更新', $this->load()['devices'][0]['memo']);
    }

    public function testResourceSaveRequiresCsrfAndAdmin(): void
    {
        $other = $this->secondClient();
        $other->setCsrfToken('invalid');
        $other->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => []])->assertStatus(403);
        $viewer = new TestHttpClient($this->client->getBaseUrl());
        $this->assertTrue($viewer->login('viewer', 'viewer123'));
        $viewer->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => []])->assertStatus(403);
    }

    public function testMissingRevisionAndDuplicateOperationsCannotBypassLock(): void
    {
        $data = $this->load();
        $device = $data['devices'][0];
        $operation = $this->deviceOperation($device);
        unset($operation['expected_revision']);
        $this->client->postJson('/api.php?action=save_resources', [
            'devices' => [$operation], 'views' => [],
        ])->assertStatus(400);
        $operation = $this->deviceOperation($device);
        $this->client->postJson('/api.php?action=save_resources', [
            'devices' => [$operation, $operation], 'views' => [],
        ])->assertStatus(400);
        $this->assertSame((int)$data['revision'], (int)$this->load()['revision']);
    }

    public function testInvalidTopologyRollsBackDeviceUpdate(): void
    {
        $data = $this->load();
        $device = $data['devices'][0];
        $device['memo'] = '不正な配線と同時に保存しない';
        $view = $this->viewOperation($data, $data['views'][0]);
        $view['view_link_routes'][] = ['view_id' => $view['id'], 'device_a_id' => (int)$device['id'],
            'device_b_id' => (int)$device['id'], 'manual_route' => []];
        $this->client->postJson('/api.php?action=save_resources', [
            'devices' => [$this->deviceOperation($device)], 'views' => [$view],
        ])->assertStatus(400);
        $current = $this->load();
        $this->assertSame((int)$data['revision'], (int)$current['revision']);
        $this->assertSame($data['devices'][0]['memo'], $current['devices'][0]['memo']);
    }

    public function testOrphanReferencesRollBackDeviceAndViewBatch(): void
    {
        $data = $this->load();
        $device = $data['devices'][0];
        $device['memo'] = '孤立参照を含むバッチでは保存しない';
        $missingId = max(array_map('intval', array_column($data['devices'], 'id'))) + 1000;
        foreach (['placement', 'route'] as $kind) {
            $view = $this->viewOperation($data, $data['views'][0]);
            if ($kind === 'placement') {
                $view['placements'][] = ['id' => 800001, 'view_id' => $view['id'],
                    'device_id' => $missingId, 'x' => 10, 'y' => 20];
            } else {
                $view['view_link_routes'][] = ['view_id' => $view['id'], 'device_a_id' => (int)$device['id'],
                    'device_b_id' => $missingId, 'manual_route' => []];
            }
            $this->client->postJson('/api.php?action=save_resources', [
                'devices' => [$this->deviceOperation($device)], 'views' => [$view],
            ])->assertStatus(400);
            $current = $this->load();
            foreach (['revision', 'monitor_revision', 'devices', 'views', 'placements', 'links', 'view_link_routes', 'canvas_notes'] as $key) {
                $this->assertSame($data[$key], $current[$key]);
            }
        }
    }

    public function testTwoNewViewTopologiesCanUseSameLocalPlacementAndPair(): void
    {
        $fixture = $this->routeFixture('共有接続テスト');
        try {
            $data = $this->load();
            $link = $fixture['connection'];
            $first = min($link['from_id'], $link['to_id']);
            $second = max($link['from_id'], $link['to_id']);
            $make = static fn(string $name, int $routeX): array => ['operation' => 'create', 'id' => 700001,
                'view' => ['id' => 700001, 'name' => $name, 'view_type' => 'topology'],
                'placements' => [
                    ['id' => 700001, 'view_id' => 700001, 'device_id' => $first, 'x' => 10, 'y' => 20],
                    ['id' => 700002, 'view_id' => 700001, 'device_id' => $second, 'x' => 30, 'y' => 40],
                ],
                'view_link_routes' => [['view_id' => 700001, 'device_a_id' => $first, 'device_b_id' => $second,
                    'manual_route' => [['x' => $routeX, 'y' => 20]]]],
                'canvas_notes' => []];
            $a = $this->save([], [$make('独立構成A', 10)]);
            $b = $this->save([], [$make('独立構成B', 30)], $this->secondClient());
            $idA = (int)$a['id_maps']['views'][700001];
            $idB = (int)$b['id_maps']['views'][700001];
            $this->assertNotSame($idA, $idB);
            $this->assertNotSame((int)$a['placements'][0]['id'], (int)$b['placements'][0]['id']);
            $this->assertFalse(array_key_exists('links', $a));
            $this->assertFalse(array_key_exists('links', $b));
            $current = $this->load();
            $this->assertSame($data['links'], $current['links']);
            foreach ([$idA => 10, $idB => 30] as $id => $routeX) {
                $routes = array_values(array_filter($current['view_link_routes'], static fn($r) => $r['view_id'] === $id));
                $this->assertSame([['view_id' => $id, 'device_a_id' => $first, 'device_b_id' => $second,
                    'manual_route' => [['x' => $routeX, 'y' => 20]]]], $routes);
            }
            $this->save([], [
                ['operation' => 'delete', 'id' => $idA, 'expected_revision' => (int)$this->find($current['views'], $idA)['resource_revision']],
                ['operation' => 'delete', 'id' => $idB, 'expected_revision' => (int)$this->find($current['views'], $idB)['resource_revision']],
            ]);
            $this->assertSame($data['links'], $this->load()['links']);
        } finally {
            $this->removeRouteFixture($fixture);
        }
    }

    public function testConcurrentWritersUseResourceRevisions(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $worker = null;
        try {
            $server->start();
            $worker = $server->spawnWorker();
            $a = new TestHttpClient($server->getBaseUrl());
            $b = new TestHttpClient($worker->getBaseUrl());
            $this->assertTrue($a->login('admin', 'admin123'));
            $this->assertTrue($b->login('admin', 'admin123'));
            $data = $this->load($a);
            $first = $data['devices'][0];
            $second = $data['devices'][1];
            $first['memo'] = '同時保存A';
            $second['memo'] = '同時保存B';
            $statuses = $this->concurrentDeviceSaves($a, $first, $b, $second);
            $this->assertSame([200, 200], $statuses);
            $current = $this->load($a);
            $this->assertSame($first['memo'], $this->find($current['devices'], (int)$first['id'])['memo']);
            $this->assertSame($second['memo'], $this->find($current['devices'], (int)$second['id'])['memo']);
            $sameA = $this->find($current['devices'], (int)$first['id']);
            $sameB = $sameA;
            $sameA['memo'] = '同じ対象A';
            $sameB['memo'] = '同じ対象B';
            $statuses = $this->concurrentDeviceSaves($a, $sameA, $b, $sameB);
            $winner = $statuses[0] === 200 ? $sameA : $sameB;
            sort($statuses);
            $this->assertSame([200, 409], $statuses);
            $this->assertSame($winner['memo'], $this->find($this->load($a)['devices'], (int)$first['id'])['memo']);
        } finally {
            $worker?->stop();
            $server->stop();
        }
    }

    private function concurrentDeviceSaves(TestHttpClient $a, array $first, TestHttpClient $b, array $second): array
    {
        $multi = curl_multi_init();
        $handles = [];
        try {
            foreach ([[$a, $first], [$b, $second]] as [$client, $device]) {
                $handle = curl_init($client->getBaseUrl() . '/api.php?action=save_resources');
                curl_setopt_array($handle, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 15,
                    CURLOPT_COOKIEFILE => $client->cookieFile,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $client->getCsrfToken()],
                    CURLOPT_POSTFIELDS => json_encode(['devices' => [$this->deviceOperation($device)], 'views' => []]),
                ]);
                $handles[] = $handle;
                curl_multi_add_handle($multi, $handle);
            }
            do {
                $result = curl_multi_exec($multi, $running);
                if ($running) {
                    curl_multi_select($multi, 1);
                }
            } while ($running && $result === CURLM_OK);
            $statuses = [];
            foreach ($handles as $handle) {
                $this->assertSame(0, curl_errno($handle));
                $statuses[] = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            }
            return $statuses;
        } finally {
            foreach ($handles as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
        }
    }

    public function testBusyDatabaseRejectsWithoutApplyingChanges(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $db = null;
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($client->login('admin', 'admin123'));
            $data = $this->load($client);
            $device = $data['devices'][0];
            $device['memo'] = 'busy時に保存しない';
            $db = new PDO('sqlite:' . $server->getDbPath());
            $db->beginTransaction();
            $db->exec('UPDATE devices SET memo = memo WHERE id = ' . (int)$device['id']);
            $client->postJson('/api.php?action=save_resources', [
                'devices' => [$this->deviceOperation($device)], 'views' => [],
            ])->assertStatus(503);
            $db->rollBack();
            $current = $this->load($client);
            $this->assertSame($data['devices'][0]['memo'], $current['devices'][0]['memo']);
            $this->assertSame((int)$data['revision'], (int)$current['revision']);
        } finally {
            if ($db?->inTransaction()) {
                $db->rollBack();
            }
            $db = null;
            $server->stop();
        }
    }

    public function testDeletionKeepsCommittedStateWhenImageCleanupNeedsRetry(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $db = null;
        try {
            $server->start();
            $client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($client->login('admin', 'admin123'));
            $db = new PDO('sqlite:' . $server->getDbPath());
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec('PRAGMA foreign_keys = ON');
            $name = str_repeat('a', 32) . '.png';
            $original = $server->getTempDir() . '/uploads/device_images/' . $name;
            $thumbDir = $server->getTempDir() . '/cache/thumbnails';
            if (!is_dir($thumbDir)) mkdir($thumbDir, 0700, true);
            $thumbnail = $thumbDir . '/thumb_320_' . $name;
            // 原本の削除失敗を隔離領域内のディレクトリで再現する。
            mkdir($original, 0700, true);
            file_put_contents($thumbnail, 'temporary thumbnail');
            $stmt = $db->prepare('INSERT INTO device_images
                (device_id, stored_name, mime_type, file_size, image_width, image_height, sort_order, created_at, updated_at)
                VALUES (1, ?, ?, 1, 1, 1, 1, ?, ?)');
            $stmt->execute([$name, 'image/png', date(DATE_ATOM), date(DATE_ATOM)]);
            $db->exec("INSERT OR REPLACE INTO device_monitor_status (device_id, status) VALUES (1, 'green')");
            $data = $this->load($client);
            $deleted = $this->save([$this->deviceOperation($this->find($data['devices'], 1), 'delete')], [], $client);
            $this->assertTrue($deleted['post_processing_required']);
            $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM devices WHERE id = 1')->fetchColumn());
            $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM device_images WHERE device_id = 1')->fetchColumn());
            $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM device_monitor_status WHERE device_id = 1')->fetchColumn());
            $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM device_image_gc')->fetchColumn());
            $this->assertFalse(is_file($thumbnail));
            $client->postJson('/api.php?action=save_resources', [
                'devices' => [$this->deviceOperation($this->find($data['devices'], 1), 'delete')], 'views' => [],
            ])->assertStatus(409);
            rmdir($original);
            $current = $this->load($client);
            $next = $this->save([$this->deviceOperation($this->find($current['devices'], 2), 'delete')], [], $client);
            $this->assertFalse($next['post_processing_required']);
            $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM device_image_gc')->fetchColumn());
        } finally {
            $db = null;
            $server->stop();
        }
    }

    private function routeFixture(string $name): array
    {
        $fixture = $this->save([
            ['operation' => 'create', 'id' => 910001, 'device' => ['id' => 910001, 'name' => $name . ' A', 'type' => 'switch']],
            ['operation' => 'create', 'id' => 910002, 'device' => ['id' => 910002, 'name' => $name . ' B', 'type' => 'switch']],
        ], [[
            'operation' => 'create', 'id' => 910000,
            'view' => ['id' => 910000, 'name' => $name, 'view_type' => 'topology'],
            'placements' => [
                ['id' => 910001, 'device_id' => 910001, 'view_id' => 910000, 'x' => 100, 'y' => 100],
                ['id' => 910002, 'device_id' => 910002, 'view_id' => 910000, 'x' => 500, 'y' => 400],
            ],
            'canvas_notes' => [],
        ]]);
        $fixture['connection'] = $this->client->postJson('/api.php?action=save_connections', ['links' => [[
            'operation' => 'create',
            'link' => ['from_id' => $fixture['id_maps']['devices'][910001], 'to_id' => $fixture['id_maps']['devices'][910002],
                'from_port_name' => 'Port A', 'to_port_name' => 'Port B', 'label' => $name],
        ]]])->assertOk()->getJson()['links'][0];
        return $fixture;
    }

    private function removeRouteFixture(array $fixture): void
    {
        $data = $this->load();
        $view = $this->find($data['views'], (int)$fixture['views'][0]['id']);
        $currentDevices = array_column($data['devices'], null, 'id');
        $devices = [];
        foreach ($fixture['devices'] as $device) {
            if (isset($currentDevices[$device['id']])) {
                $devices[] = $this->deviceOperation($currentDevices[$device['id']], 'delete');
            }
        }
        $this->save($devices, [['operation' => 'delete', 'id' => (int)$view['id'], 'expected_revision' => (int)$view['resource_revision']]]);
    }

    public function testManualRouteViewSaveLifecycle(): void
    {
        $fixture = $this->routeFixture('手動経路保持');
        try {
            $viewId = (int)$fixture['views'][0]['id'];
            $link = $fixture['connection'];
            $a = min($link['from_id'], $link['to_id']);
            $b = max($link['from_id'], $link['to_id']);
            $this->assertSame([], $fixture['view_link_routes']);
            $operation = $this->viewOperation($fixture, $fixture['views'][0]);
            $stale = $operation;
            $points = [
                ['x' => 120, 'y' => 10], ['x' => 120, 'y' => 80],
                ['x' => 240, 'y' => 80], ['x' => 240, 'y' => 160],
                ['x' => 360, 'y' => 160], ['x' => 360, 'y' => 240],
                ['x' => 480, 'y' => 240], ['x' => 480, 'y' => 320],
            ];
            $operation['view']['show_connections'] = 0;
            $operation['view_link_routes'] = [[
                'device_a_id' => $b, 'device_b_id' => $a, 'manual_route' => array_reverse($points),
            ]];
            // A stale view-owned link payload must not alter the common connection.
            $operation['links'] = [array_replace($link, ['label' => '旧形式からは変更できない'])];
            $saved = $this->save([], [$operation]);
            $route = ['view_id' => $viewId, 'device_a_id' => $a, 'device_b_id' => $b, 'manual_route' => $points];
            $this->assertSame([$route], $saved['view_link_routes']);
            $this->assertSame(0, $saved['views'][0]['show_connections']);
            $this->assertSame([], $saved['deleted_link_ids']);
            $this->assertTrue((int)$saved['views'][0]['resource_revision'] > (int)$operation['expected_revision']);
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$stale]])->assertStatus(409);
            $current = $this->load();
            $this->assertSame($link, $this->find($current['links'], (int)$link['id']));
            $moved = $this->viewOperation($current, $this->find($current['views'], $viewId));
            $moved['placements'] = [];
            unset($moved['view_link_routes'], $moved['view']['show_connections']);
            $this->save([], [$moved]);
            $current = $this->load();
            $this->assertSame([$route], array_values(array_filter($current['view_link_routes'], static fn($r) => $r['view_id'] === $viewId)));
            $this->assertSame(0, $this->find($current['views'], $viewId)['show_connections']);
            $this->assertSame($link, $this->find($current['links'], (int)$link['id']));
            $automatic = $this->viewOperation($current, $this->find($current['views'], $viewId));
            $automatic['view_link_routes'] = [];
            $this->save([], [$automatic]);
            $current = $this->load();
            $this->assertSame([], array_values(array_filter($current['view_link_routes'], static fn($r) => $r['view_id'] === $viewId)));
            // Both generations of the full-save client preserve common links and unrelated routes.
            $route['manual_route'] = [['x' => -0.5, 'y' => 25], ['x' => -0.5, 'y' => 75]];
            $current['view_link_routes'][] = $route;
            $full = $this->client->postJson('/api.php?action=save', $current)->assertOk()->getJson();
            $this->assertSame([$route], array_values(array_filter($full['view_link_routes'], static fn($r) => $r['view_id'] === $viewId)));
            $this->assertSame($link, $this->find($full['links'], (int)$link['id']));
            unset($full['view_link_routes']);
            $full['links'] = [];
            $legacy = $this->client->postJson('/api.php?action=save', $full)->assertOk()->getJson();
            $this->assertSame([$route], array_values(array_filter($legacy['view_link_routes'], static fn($r) => $r['view_id'] === $viewId)));
            $this->assertSame($link, $this->find($legacy['links'], (int)$link['id']));

            $currentView = $this->find($legacy['views'], $viewId);
            $deleted = $this->save([$this->deviceOperation($this->find($legacy['devices'], $link['from_id']), 'delete')]);
            $this->assertSame([$link['id']], $deleted['deleted_link_ids']);
            $this->assertSame([$link['from_port_id']], $deleted['deleted_device_port_ids']);
            // No placements remain, but deleting the device must still return its affected route owner.
            $this->assertSame([$viewId], $deleted['affected_view_ids']);
            $this->assertSame([], $deleted['view_link_routes']);
            $this->assertTrue($deleted['views'][0]['resource_revision'] > $currentView['resource_revision']);
            $this->assertSame($link['to_id'], $this->find($this->load()['device_ports'], $link['to_port_id'])['device_id']);
        } finally {
            $this->removeRouteFixture($fixture);
        }
    }

    public function testInvalidManualRouteRollsBackBatch(): void
    {
        $fixture = $this->routeFixture('手動経路検証');
        try {
            $device = $fixture['devices'][0];
            $originalMemo = $device['memo'];
            $device['memo'] = '不正経路と同時には保存しない';
            $operation = $this->viewOperation($fixture, $fixture['views'][0]);
            $revision = (int)$fixture['views'][0]['resource_revision'];
            $invalid = [
                [],
                ['manual_route' => null],
                ['manual_route' => '[]'],
                ['manual_route' => new \stdClass()],
                ['manual_route' => (object)[0 => ['x' => 1, 'y' => 2]]],
                ['manual_route' => array_fill(0, 9, ['x' => 1, 'y' => 2])],
                ['manual_route' => [['x' => '1', 'y' => 2]]],
                ['manual_route' => [['x' => true, 'y' => 2]]],
                ['manual_route' => [['x' => 1, 'y' => null]]],
                ['manual_route' => [['x' => 1]]],
                ['manual_route' => [['x' => 1, 'y' => 2, 'z' => 3]]],
                ['manual_route' => [['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1]]],
            ];
            foreach ($invalid as $route) {
                $candidate = $operation;
                $candidate['view_link_routes'] = [$route + [
                    'device_a_id' => $fixture['connection']['from_id'], 'device_b_id' => $fixture['connection']['to_id'],
                ]];
                $this->client->postJson('/api.php?action=save_resources', [
                    'devices' => [$this->deviceOperation($device)], 'views' => [$candidate],
                ])->assertStatus(400);
                $loaded = $this->load();
                $this->assertSame($originalMemo, $this->find($loaded['devices'], (int)$device['id'])['memo']);
                $this->assertSame($revision, (int)$this->find($loaded['views'], (int)$operation['id'])['resource_revision']);
                $this->assertSame([], array_values(array_filter($loaded['view_link_routes'],
                    static fn($r) => $r['view_id'] === $operation['id'])));
            }

            $pair = [
                'device_a_id' => $fixture['connection']['from_id'], 'device_b_id' => $fixture['connection']['to_id'],
                'manual_route' => [['x' => 12, 'y' => 20]],
            ];
            $otherId = $this->load()['devices'][0]['id'];
            $wrongPair = array_replace($pair, ['device_b_id' => $otherId]);
            $reject = function (array $candidate): void {
                $this->client->postJson('/api.php?action=save_resources', [
                    'devices' => [], 'views' => [$candidate],
                ])->assertStatus(400);
            };
            $reject(array_replace($operation, ['view_link_routes' => [$wrongPair]]));
            $reject(array_replace($operation, ['view_link_routes' => [$pair, $pair]]));
            $reject(array_replace($operation, [
                'view' => array_replace($operation['view'], ['view_type' => 'rack']),
                'placements' => [], 'view_link_routes' => [$pair],
            ]));
            foreach ([-1, 2, true, '0', null] as $showConnections) {
                $reject(array_replace($operation, ['view' => array_replace($operation['view'], ['show_connections' => $showConnections])]));
            }
        } finally {
            $this->removeRouteFixture($fixture);
        }
    }

    public function testVersionSixMigrationPreservesAutoAndTracksRouteChanges(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::configure($db);
        migrateDatabaseToVersion1($db);
        migrateDatabaseToVersion2($db);
        migrateDatabaseToVersion3($db);
        migrateDatabaseToVersion4($db);
        migrateDatabaseToVersion5($db);
        migrateDatabaseToVersion6($db);
        $db->exec("INSERT INTO devices (id, name, type) VALUES (1, '移行A', 'switch'), (2, '移行B', 'switch')");
        $db->exec("INSERT INTO views (id, name) VALUES (1, '旧経路')");
        $db->exec("INSERT INTO links (id, view_id, from_id, to_id, label) VALUES (1, 1, 1, 2, '既存リンク')");
        $revision = (int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn();
        migrateDatabaseToVersion7($db);
        $link = $db->query('SELECT * FROM links WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('既存リンク', $link['label']);
        $this->assertSame('auto', $link['route_mode']);
        $this->assertSame('[]', $link['manual_route']);
        $this->assertSame($revision, (int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn());
        $db->exec("UPDATE links SET route_mode = 'manual', manual_route = '[{\"x\":10,\"y\":20}]' WHERE id = 1");
        $manualRevision = (int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn();
        $this->assertTrue($manualRevision > $revision);
        migrateDatabaseToVersion7($db);
        $this->assertSame('[{"x":10,"y":20}]', $db->query('SELECT manual_route FROM links WHERE id = 1')->fetchColumn());
        $this->assertSame($manualRevision, (int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn());
        foreach (['{}', 'invalid-json', json_encode(array_fill(0, 9, ['x' => 1, 'y' => 2]))] as $invalid) {
            try {
                $db->prepare('UPDATE links SET manual_route = ? WHERE id = 1')->execute([$invalid]);
                $this->fail('DB制約違反の経路が保存されました');
            } catch (\PDOException $e) {
                $this->assertSame($manualRevision, (int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn());
            }
        }
        $db->exec("UPDATE links SET route_mode = 'auto', manual_route = '[]' WHERE id = 1");
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn() > $manualRevision);
    }

    public function testVersionFiveMigrationPreservesExistingData(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::configure($db);
        migrateDatabaseToVersion1($db);
        migrateDatabaseToVersion2($db);
        migrateDatabaseToVersion3($db);
        migrateDatabaseToVersion4($db);
        migrateDatabaseToVersion5($db);
        $db->exec("INSERT INTO devices (id, name, type) VALUES (123, '移行確認', 'switch')");
        $db->exec("INSERT INTO views (id, name) VALUES (123, '移行ビュー')");
        migrateDatabase($db);
        $this->assertSame(APP_DATABASE_SCHEMA_VERSION, (int)$db->query('PRAGMA user_version')->fetchColumn());
        $this->assertSame('移行確認', $db->query('SELECT name FROM devices WHERE id = 123')->fetchColumn());
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM devices WHERE id = 123')->fetchColumn() > 0);
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id = 123')->fetchColumn() > 0);
        migrateDatabase($db);
        $this->assertSame('移行ビュー', $db->query('SELECT name FROM views WHERE id = 123')->fetchColumn());
    }
    private function noteFixture(string $name): array
    {
        return $this->save([], [[
            'operation' => 'create', 'id' => 920000,
            'view' => ['id' => 920000, 'name' => $name, 'view_type' => 'floor'],
            'placements' => [], 'view_link_routes' => [],
            'canvas_notes' => [['id' => 920001, 'view_id' => 920000, 'text' => " 行1\n行2 <b>文字</b> ",
                'background_color' => '#fff3b0', 'text_color' => '#abcdef']],
        ]]);
    }

    private function removeNoteFixture(array $fixture): void
    {
        $data = $this->load();
        foreach ($data['views'] as $view) {
            if ((int)$view['id'] === (int)$fixture['views'][0]['id']) {
                $this->save([], [['operation' => 'delete', 'id' => (int)$view['id'],
                    'expected_revision' => (int)$view['resource_revision']]]);
            }
        }
    }

    public function testCanvasNotesRoundTripUpdateDeleteAndViewCascade(): void
    {
        $fixture = $this->noteFixture('メモ保存操作');
        try {
            $viewId = (int)$fixture['views'][0]['id'];
            $noteId = (int)$fixture['id_maps']['canvas_notes'][920001];
            $this->assertNotSame(920001, $noteId);
            $note = $fixture['canvas_notes'][0];
            $this->assertSame($viewId, (int)$note['view_id']);
            $this->assertSame(" 行1\n行2 <b>文字</b> ", $note['text']);
            $this->assertSame('#FFF3B0', $note['background_color']);
            $this->assertSame('#ABCDEF', $note['text_color']);
            $this->assertSame(220.0, (float)$note['width']);
            $this->assertSame(120.0, (float)$note['height']);
            $this->assertSame(0.85, (float)$note['background_opacity']);
            $data = $this->load();
            $operation = $this->viewOperation($data, $this->find($data['views'], $viewId));
            $operation['view']['view_type'] = 'topology';
            $operation['canvas_notes'][0] = array_replace($note, [
                'text' => '', 'x' => 12.5, 'y' => 22, 'width' => 2000, 'height' => 60,
                'background_opacity' => 0.2, 'font_size' => 32, 'text_color' => '#123456',
            ]);
            $saved = $this->save([], [$operation]);
            $this->assertSame($noteId, (int)$saved['canvas_notes'][0]['id']);
            $this->assertSame('', $saved['canvas_notes'][0]['text']);
            $this->assertSame(12.5, (float)$saved['canvas_notes'][0]['x']);
            $this->assertSame(32.0, (float)$saved['canvas_notes'][0]['font_size']);
            $this->assertTrue((int)$saved['views'][0]['resource_revision'] > (int)$operation['expected_revision']);
            $data = $this->load();
            $operation = $this->viewOperation($data, $this->find($data['views'], $viewId));
            $operation['canvas_notes'] = [];
            $this->assertSame([], $this->save([], [$operation])['canvas_notes']);
            $data = $this->load();
            $operation = $this->viewOperation($data, $this->find($data['views'], $viewId));
            $operation['canvas_notes'] = [$note];
            $new = $this->save([], [$operation]);
            $this->assertTrue((int)$new['canvas_notes'][0]['id'] > $noteId);
            $this->removeNoteFixture($fixture);
            $this->assertSame([], array_values(array_filter($this->load()['canvas_notes'],
                static fn($row) => (int)$row['view_id'] === $viewId)));
        } finally {
            $this->removeNoteFixture($fixture);
        }
    }

    public function testCanvasNoteViewConflictsAndViewerCannotSave(): void
    {
        $a = $this->noteFixture('メモ競合A');
        $b = $this->noteFixture('メモ競合B');
        try {
            $data = $this->load();
            $opA = $this->viewOperation($data, $this->find($data['views'], (int)$a['views'][0]['id']));
            $opB = $this->viewOperation($data, $this->find($data['views'], (int)$b['views'][0]['id']));
            $opA['canvas_notes'][0]['text'] = '確定A';
            $this->save([], [$opA]);
            $opB['canvas_notes'][0]['text'] = '独立B';
            // 別ビューの実IDを仮IDとして送っても、そのビューのメモを上書きしない。
            $opB['canvas_notes'][0]['id'] = (int)$a['canvas_notes'][0]['id'];
            $savedB = $this->save([], [$opB], $this->secondClient());
            $this->assertNotSame((int)$a['canvas_notes'][0]['id'], (int)$savedB['canvas_notes'][0]['id']);
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$opA]])->assertStatus(409);
            $latest = $this->load();
            $batchB = $this->viewOperation($latest, $this->find($latest['views'], (int)$b['views'][0]['id']));
            $batchB['canvas_notes'][0]['text'] = '競合batchで変更しない';
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$opA, $batchB]])->assertStatus(409);
            $this->assertSame('独立B', $this->find($this->load()['canvas_notes'], (int)$savedB['canvas_notes'][0]['id'])['text']);
            $viewer = new TestHttpClient($this->client->getBaseUrl());
            $this->assertTrue($viewer->login('viewer', 'viewer123'));
            $visible = $this->load($viewer);
            $this->assertSame('確定A', $this->find($visible['canvas_notes'], (int)$a['canvas_notes'][0]['id'])['text']);
            $viewer->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$opA]])->assertStatus(403);
            $viewer->postJson('/api.php?action=save', $visible)->assertStatus(403);
        } finally {
            $this->removeNoteFixture($a);
            $this->removeNoteFixture($b);
        }
    }

    public function testInvalidCanvasNotesRejectAndRollBackBatch(): void
    {
        $fixture = $this->noteFixture('メモ不正入力');
        try {
            $data = $this->load();
            $view = $this->find($data['views'], (int)$fixture['views'][0]['id']);
            $operation = $this->viewOperation($data, $view);
            $device = $data['devices'][0];
            $device['memo'] = '不正メモと同時に保存しない';
            $invalid = [
                ['x' => -1], ['x' => '10'], ['x' => true], ['x' => null], ['y' => -1],
                ['width' => 119], ['width' => 2001], ['height' => 59], ['height' => 2001],
                ['background_opacity' => 0.19], ['background_opacity' => 1.01],
                ['font_size' => 11], ['font_size' => 33], ['background_color' => '#fff'],
                ['text_color' => 'red'], ['background_color' => null], ['text' => null],
                ['text' => str_repeat('あ', 1001)], ['id' => '12'], ['view_id' => 999999],
            ];
            foreach ($invalid as $change) {
                $candidate = $operation;
                $candidate['canvas_notes'][0] = array_replace($candidate['canvas_notes'][0], $change);
                $this->client->postJson('/api.php?action=save_resources', [
                    'devices' => [$this->deviceOperation($device)], 'views' => [$candidate],
                ])->assertStatus(400);
                $loaded = $this->load();
                $this->assertSame((int)$data['revision'], (int)$loaded['revision']);
                $this->assertSame($data['devices'][0]['memo'], $this->find($loaded['devices'], (int)$device['id'])['memo']);
                $this->assertSame($data['canvas_notes'], $loaded['canvas_notes']);
            }
            $duplicate = $operation;
            $duplicate['canvas_notes'][] = $duplicate['canvas_notes'][0];
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$duplicate]])->assertStatus(400);
            $missing = $operation;
            unset($missing['canvas_notes']);
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$missing]])->assertStatus(400);
            $nonfinite = $operation;
            $nonfinite['canvas_notes'][0]['x'] = '__NONFINITE__';
            $json = str_replace('"__NONFINITE__"', '1e309', json_encode(['devices' => [], 'views' => [$nonfinite]]));
            $this->client->request('POST', '/api.php?action=save_resources', $json, [
                'Content-Type' => 'application/json', 'X-CSRF-Token' => $this->client->getCsrfToken(),
            ])->assertStatus(400);
            $this->assertSame((int)$data['revision'], (int)$this->load()['revision']);
            $candidate = $data;
            $candidate['canvas_notes'][0]['x'] = -1;
            $this->client->postJson('/api.php?action=save', $candidate)->assertStatus(400);
            $this->assertSame((int)$data['revision'], (int)$this->load()['revision']);
            // トランザクション内で採番した後の重複エラーでもカウンターを含めて戻す。
            $newNote = ['id' => 960001, 'view_id' => (int)$view['id'], 'text' => '採番rollback'];
            $duplicateNew = $operation;
            $duplicateNew['canvas_notes'] = [$newNote, $newNote];
            $this->client->postJson('/api.php?action=save_resources', ['devices' => [], 'views' => [$duplicateNew]])->assertStatus(400);
            $this->assertSame((int)$data['revision'], (int)$this->load()['revision']);
            $next = $operation;
            $next['canvas_notes'][] = $newNote;
            $saved = $this->save([], [$next]);
            $this->assertSame((int)$fixture['canvas_notes'][0]['id'] + 1, (int)$saved['id_maps']['canvas_notes'][960001]);
        } finally {
            $this->removeNoteFixture($fixture);
        }
    }

    public function testFullSaveCanvasNotesUsesSafeIdsAndPreservesText(): void
    {
        $fixture = $this->noteFixture('メモ全体保存');
        try {
            $data = $this->load();
            $data['canvas_notes'][] = ['id' => 930001, 'view_id' => (int)$fixture['views'][0]['id'],
                'text' => str_repeat('𠀀', 1000)];
            $saved = $this->client->postJson('/api.php?action=save', $data)->assertOk()->getJson();
            $id = (int)$saved['id_maps']['canvas_notes'][930001];
            $this->assertNotSame(930001, $id);
            $this->assertSame(str_repeat('𠀀', 1000), $this->find($saved['canvas_notes'], $id)['text']);
            $this->assertSame($fixture['canvas_notes'][0]['text'],
                $this->find($saved['canvas_notes'], (int)$fixture['canvas_notes'][0]['id'])['text']);
            $loaded = $this->load();
            $this->assertSame($saved['canvas_notes'], $loaded['canvas_notes']);
            foreach ([[], ['canvas_notes' => null], ['canvas_notes' => 'invalid'],
                ['canvas_notes' => ['unexpected' => []]]] as $invalidNotes) {
                $candidate = array_replace($loaded, $invalidNotes);
                if (!array_key_exists('canvas_notes', $invalidNotes)) {
                    unset($candidate['canvas_notes']);
                }
                $this->client->postJson('/api.php?action=save', $candidate)->assertStatus(400);
                $unchanged = $this->load();
                $this->assertSame($loaded['canvas_notes'], $unchanged['canvas_notes']);
                $this->assertSame($loaded['views'], $unchanged['views']);
                $this->assertSame($loaded['revision'], $unchanged['revision']);
            }
            $loaded['canvas_notes'] = array_values(array_filter($loaded['canvas_notes'], static fn($row) => (int)$row['id'] !== $id));
            $deleted = $this->client->postJson('/api.php?action=save', $loaded)->assertOk()->getJson();
            $this->assertSame($loaded['canvas_notes'], $deleted['canvas_notes']);
        } finally {
            $this->removeNoteFixture($fixture);
        }
    }

    public function testVersionSevenMigrationAddsNotesAndOwnerTriggers(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::configure($db);
        foreach (range(1, 7) as $version) {
            ('migrateDatabaseToVersion' . $version)($db);
        }
        $db->exec("INSERT INTO views (id, name) VALUES (1, '移行前A'), (2, '移行前B')");
        $before = $db->query('SELECT id, resource_revision FROM views ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        migrateDatabase($db);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM canvas_notes')->fetchColumn());
        $this->assertSame($before, $db->query('SELECT id, resource_revision FROM views ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR));
        $db->exec("INSERT INTO canvas_notes (id, view_id, text) VALUES (123, 1, '移行後')");
        $this->assertSame(123, (int)$db->query("SELECT value FROM resource_sequences WHERE name = 'canvas_notes'")->fetchColumn());
        $insertRevision = (int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn();
        $this->assertTrue($insertRevision > (int)$before[1]);
        $db->exec('UPDATE canvas_notes SET view_id = 2 WHERE id = 123');
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn() > $insertRevision);
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id = 2')->fetchColumn() > (int)$before[2]);
        migrateDatabaseToVersion8($db);
        $this->assertSame('移行後', $db->query('SELECT text FROM canvas_notes WHERE id = 123')->fetchColumn());
        foreach (["x = -1", "width = 119", "background_color = '#fff3b0'", 'background_opacity = 0.1', 'font_size = 33'] as $assignment) {
            try {
                $db->exec("UPDATE canvas_notes SET {$assignment} WHERE id = 123");
                $this->fail('不正メモがDBに保存されました');
            } catch (\PDOException $e) {
                $this->assertSame('移行後', $db->query('SELECT text FROM canvas_notes WHERE id = 123')->fetchColumn());
            }
        }
        $beforeDelete = (int)$db->query('SELECT resource_revision FROM views WHERE id = 2')->fetchColumn();
        $db->exec('DELETE FROM canvas_notes WHERE id = 123');
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id = 2')->fetchColumn() > $beforeDelete);
        $db->exec("INSERT INTO canvas_notes (id, view_id, text) VALUES (124, 2, '連鎖削除')");
        $db->exec('DELETE FROM views WHERE id = 2');
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM canvas_notes')->fetchColumn());
        $this->assertSame(124, (int)$db->query("SELECT value FROM resource_sequences WHERE name = 'canvas_notes'")->fetchColumn());
    }
    public function testLinkSystemMasterAndAssignmentRevisionsAreIndependent(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $this->checkLinkSystemMasterAndAssignmentRevisions();
        } finally {
            $this->client = $originalClient;
            $server->stop();
        }
    }

    public function testLinkSystemCreateReturnsItsOwnIdForDuplicateNames(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $first = $this->client->postJson('/api.php?action=create_link_system', [
                'name' => '同名系統', 'color_key' => 'indigo',
            ])->assertOk()->getJson();
            $original = $this->find($first['link_systems'], $first['created_id']);
            $second = $this->client->postJson('/api.php?action=create_link_system', [
                'name' => '同名系統', 'color_key' => 'teal',
            ])->assertOk()->getJson();
            $this->assertNotSame($first['created_id'], $second['created_id']);
            $created = $this->find($second['link_systems'], $second['created_id']);
            $this->assertSame('同名系統', $created['name']);
            $this->assertSame('teal', $created['color_key']);
            $this->assertSame($original, $this->find($second['link_systems'], $first['created_id']));
            $updated = $this->client->postJson('/api.php?action=update_link_system', [
                'id' => $second['created_id'], 'expected_revision' => (int)$created['resource_revision'],
                'name' => '新規系統を変更', 'color_key' => 'violet',
            ])->assertOk()->getJson();
            $changed = $this->find($updated['link_systems'], $second['created_id']);
            $this->assertSame('新規系統を変更', $changed['name']);
            $this->assertSame('violet', $changed['color_key']);
            $this->assertSame($original, $this->find($updated['link_systems'], $first['created_id']));
            $deleted = $this->client->postJson('/api.php?action=delete_link_system', [
                'id' => $second['created_id'], 'expected_revision' => (int)$changed['resource_revision'],
            ])->assertOk()->getJson();
            $this->assertSame([$original], $deleted['link_systems']);
        } finally {
            $this->client = $originalClient;
            $server->stop();
        }
    }

    private function checkLinkSystemMasterAndAssignmentRevisions(): void
    {
        $before = $this->load();
        $created = $this->client->postJson('/api.php?action=create_link_system', [
            'name' => '  基幹接続  ', 'color_key' => 'indigo',
        ])->assertOk()->getJson();
        $system = $created['link_systems'][count($created['link_systems']) - 1];
        $id = (int)$system['id'];
        $updateLinkSystem = fn(array $link, mixed $systemId) => $this->client->postJson('/api.php?action=save_connections', [
            'links' => [['operation' => 'update', 'id' => $link['id'], 'expected_revision' => $link['resource_revision'],
                'link' => ['system_id' => $systemId]]],
        ]);
        try {
            $this->assertSame('基幹接続', $system['name']);
            $this->assertSame(0, (int)$system['usage_count']);
            $this->assertSame($before['views'], $this->load()['views']);
            $updated = $this->client->postJson('/api.php?action=update_link_system', [
                'id' => $id, 'expected_revision' => (int)$system['resource_revision'],
                'name' => '更新済み系統', 'color_key' => 'teal',
            ])->assertOk()->getJson();
            $currentSystem = $this->find($updated['link_systems'], $id);
            $this->assertTrue((int)$currentSystem['resource_revision'] > (int)$system['resource_revision']);
            $this->assertSame($before['views'], $this->load()['views']);
            foreach (['update_link_system', 'delete_link_system'] as $action) {
                $this->client->postJson('/api.php?action=' . $action, [
                    'id' => $id, 'expected_revision' => (int)$system['resource_revision'],
                    'name' => '古い変更', 'color_key' => 'cyan',
                ])->assertStatus(409);
            }
            $data = $this->load();
            $link = $data['links'][0];
            $saved = $updateLinkSystem($link, $id)->assertOk()->getJson();
            $this->assertSame($id, $saved['links'][0]['system_id']);
            $this->assertTrue($saved['links'][0]['resource_revision'] > $link['resource_revision']);
            $this->assertSame($data['views'], $this->load()['views']);
            $this->assertSame(1, (int)$this->find($this->client->get('/api.php?action=list_link_systems')->assertOk()->getJson()['link_systems'], $id)['usage_count']);
            $this->client->postJson('/api.php?action=delete_link_system', [
                'id' => $id, 'expected_revision' => (int)$currentSystem['resource_revision'],
            ])->assertStatus(400);

            $data = $this->load();
            foreach ([0, -1, '1', 1.5, true, [], 2147483647] as $invalid) {
                $updateLinkSystem($saved['links'][0], $invalid)->assertStatus(400);
                $this->assertSame($data, $this->load(), '未知・不正参照では共通接続を保存しない');
            }
            $data['links'][0]['system_id'] = null;
            $full = $this->client->postJson('/api.php?action=save', $data)->assertOk()->getJson();
            $this->assertSame($id, $full['links'][0]['system_id']);
            $this->assertSame($currentSystem['resource_revision'], $this->find($full['link_systems'], $id)['resource_revision']);
        } finally {
            $data = $this->load();
            foreach ($data['links'] as $link) {
                if (($link['system_id'] ?? null) === $id) {
                    $cleared = $updateLinkSystem($link, null)->assertOk()->getJson();
                    $this->assertNull($cleared['links'][0]['system_id']);
                }
            }
            $systems = $this->client->get('/api.php?action=list_link_systems')->assertOk()->getJson()['link_systems'];
            $system = $this->find($systems, $id);
            $this->client->postJson('/api.php?action=delete_link_system', [
                'id' => $id, 'expected_revision' => (int)$system['resource_revision'],
            ])->assertOk();
        }
    }

    public function testLinkSystemValidationAuthorizationAndMethods(): void
    {
        $before = $this->load();
        foreach (['', "　 \n ", str_repeat('接', 101), 123, []] as $name) {
            $this->client->postJson('/api.php?action=create_link_system', ['name' => $name, 'color_key' => 'indigo'])->assertStatus(400);
        }
        foreach (['red', '', null, []] as $color) {
            $this->client->postJson('/api.php?action=create_link_system', ['name' => '試験', 'color_key' => $color])->assertStatus(400);
        }
        $this->assertSame($before, $this->load());
        $viewer = new TestHttpClient($this->client->getBaseUrl());
        $this->assertTrue($viewer->login('viewer', 'viewer123'));
        $viewer->get('/api.php?action=list_link_systems')->assertOk();
        foreach (['create_link_system', 'update_link_system', 'delete_link_system'] as $action) {
            $viewer->postJson('/api.php?action=' . $action, ['name' => '禁止', 'color_key' => 'teal'])->assertStatus(403);
            $this->client->get('/api.php?action=' . $action)->assertStatus(405);
            $this->client->postJson('/api.php?action=' . $action, [], ['X-CSRF-Token' => 'invalid'])->assertStatus(403);
        }
        $this->client->postJson('/api.php?action=list_link_systems', [])->assertStatus(405);
        $valid = $this->client->postJson('/api.php?action=create_link_system', [
            'name' => str_repeat('接', 100), 'color_key' => 'olive',
        ])->assertOk()->getJson();
        $system = $valid['link_systems'][count($valid['link_systems']) - 1];
        foreach ([0, '1', true, 1.5] as $invalid) {
            $this->client->postJson('/api.php?action=delete_link_system', [
                'id' => $invalid, 'expected_revision' => (int)$system['resource_revision'],
            ])->assertStatus(400);
            $this->client->postJson('/api.php?action=delete_link_system', [
                'id' => (int)$system['id'], 'expected_revision' => $invalid,
            ])->assertStatus(400);
        }
        $this->client->postJson('/api.php?action=delete_link_system', [
            'id' => (int)$system['id'], 'expected_revision' => (int)$system['resource_revision'],
        ])->assertOk();
    }

    public function testVersionEightMigrationPreservesLinksAndViewRevisions(): void
    {
        require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
        $db = new PDO('sqlite::memory:');
        \Netarium\Core\Database::configure($db);
        foreach (range(1, 8) as $version) {
            ('migrateDatabaseToVersion' . $version)($db);
        }
        $db->exec("INSERT INTO views (id, name) VALUES (1, '既存ビュー')");
        $db->exec("INSERT INTO devices (id, name) VALUES (1, '機器A'), (2, '機器B')");
        $db->exec("INSERT INTO links (id, view_id, from_id, to_id, label) VALUES (1, 1, 1, 2, '既存接続')");
        $before = $db->query('SELECT * FROM links')->fetchAll(PDO::FETCH_ASSOC);
        $revision = $db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn();
        migrateDatabaseToVersion9($db);
        $after = $db->query('SELECT * FROM links')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertNull($after[0]['system_id']);
        unset($after[0]['system_id']);
        $this->assertSame($before, $after);
        $this->assertSame($revision, $db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn());
        $db->exec("INSERT INTO link_systems (id, name, color_key) VALUES (1, '共通', 'cyan')");
        $db->exec("UPDATE link_systems SET color_key = 'brown' WHERE id = 1");
        $this->assertSame($revision, $db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn());
        $db->exec('UPDATE links SET system_id = 1 WHERE id = 1');
        $this->assertTrue((int)$db->query('SELECT resource_revision FROM views WHERE id = 1')->fetchColumn() > (int)$revision);
        $db->exec("INSERT INTO views (id, name) VALUES (2, '別ビュー')");
        $db->exec('INSERT INTO links (id, view_id, from_id, to_id, system_id) VALUES (2, 2, 1, 2, 1)');
        $this->assertSame(2, (int)(new \Netarium\Services\Topology\LinkSystemService($db))->list()['link_systems'][0]['usage_count']);
        try {
            $db->exec('DELETE FROM link_systems WHERE id = 1');
            $this->fail('使用中マスタの参照整合が保護されていません');
        } catch (\PDOException $e) {
            $this->assertSame(1, (int)$db->query('SELECT system_id FROM links WHERE id = 1')->fetchColumn());
        }
        migrateDatabaseToVersion9($db);
        $this->assertSame('共通', $db->query('SELECT name FROM link_systems WHERE id = 1')->fetchColumn());
    }
    public function testLinkSystemUpdateAllowsRevisionExceedingIdLimit(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $db = new PDO('sqlite:' . $server->getDbPath());
            $created = $this->client->postJson('/api.php?action=create_link_system', [
                'name' => '世代上限超過系統', 'color_key' => 'indigo',
            ])->assertOk()->getJson();
            $system = $created['link_systems'][count($created['link_systems']) - 1];
            $id = (int)$system['id'];
            // 世代番号を ID 上限 (9007199254740991) より大きい値に設定
            $hugeRevision = \Netarium\Core\ResourceId::MAX + 100;
            $db->exec("UPDATE link_systems SET resource_revision = {$hugeRevision} WHERE id = {$id}");
            // expected_revision が ID 上限を超えていても、正の整数として受理される
            $updated = $this->client->postJson('/api.php?action=update_link_system', [
                'id' => $id,
                'expected_revision' => $hugeRevision,
                'name' => '世代更新成功',
                'color_key' => 'teal',
            ])->assertOk()->getJson();
            $current = $this->find($updated['link_systems'], $id);
            $this->assertSame('世代更新成功', $current['name']);
            // 不一致なら 409
            $this->client->postJson('/api.php?action=update_link_system', [
                'id' => $id,
                'expected_revision' => $hugeRevision,
                'name' => '競合',
                'color_key' => 'cyan',
            ])->assertStatus(409);
        } finally {
            $this->client = $originalClient;
            $db = null;
            $server->stop();
        }
    }

    public function testNormalizeLedgerTextUnicodeCodepointSafety(): void
    {
        // 38個の4バイト文字（38コードポイント、152バイト）。上限150文字で切断されず完全に保持される
        $surrogate38 = str_repeat('𠀀', 38);
        $normalized = \Netarium\Core\Request::normalizeLedgerText($surrogate38, 150);
        $this->assertSame($surrogate38, $normalized);
        $this->assertSame(152, strlen($normalized));
        $this->assertSame(1, preg_match('//u', $normalized));

        // 151個の4バイト文字（151コードポイント、604バイト）。正確に150文字（600バイト）へ切り詰められ、不正UTF-8にならない
        $surrogate151 = str_repeat('𠀀', 151);
        $truncated = \Netarium\Core\Request::normalizeLedgerText($surrogate151, 150);
        $this->assertSame(str_repeat('𠀀', 150), $truncated);
        $this->assertSame(600, strlen($truncated));
        $this->assertSame(1, preg_match('//u', $truncated));

        // 改行を含む複合テキスト
        $multiline = "1行目\r\n2行目\n" . str_repeat('界', 150);
        $normMulti = \Netarium\Core\Request::normalizeLedgerText($multiline, 20);
        $this->assertSame(1, preg_match('//u', $normMulti));

        // 境界値
        $this->assertSame('', \Netarium\Core\Request::normalizeLedgerText('abc', 0));
        $this->assertSame('', \Netarium\Core\Request::normalizeLedgerText('abc', -1));
        $this->assertSame('', \Netarium\Core\Request::normalizeLedgerText([], 10));
    }

    public function testUnicodeFallbacksPreserveSavedLocationsAndBackupRoundTrips(): void
    {
        $root = dirname(__DIR__, 2);
        $script = <<<'PHP'
require 'tests/TestCase.php';
require 'tests/TestHttpClient.php';
require 'tests/TestServer.php';
require 'tests/suites/ResourceSaveTest.php';
require 'tests/suites/CsvTest.php';
require 'tests/suites/BackupTest.php';
$server = new \Netarium\Tests\TestServer(getcwd(), getenv('NETARIUM_TEST_UNICODE_GUARD'));
try {
    $server->start();
    $client = new \Netarium\Tests\TestHttpClient($server->getBaseUrl());
    if (!$client->login('admin', 'admin123')) {
        throw new \RuntimeException('Synthetic login failed');
    }
    $resources = new \Netarium\Tests\Suites\ResourceSaveTest($client);
    $resources->testNormalizeLedgerTextUnicodeCodepointSafety();
    $csv = new \Netarium\Tests\Suites\CsvTest($client);
    $csv->testGetUtf8TextLengthCodepointAccuracy();
    // Exercise save/load/ZIP preview/restore at the 150-codepoint boundary.
    $backup = new \Netarium\Tests\Suites\BackupTest($client);
    $backup->testSavedLocationBoundariesRoundTripThroughBackup();
    $device = $client->get('/api.php?action=load')->assertOk()->getJson()['devices'][0];
    $value = str_repeat("\u{20000}", 38);
    $device['location'] = $value;
    $client->postJson('/api.php?action=save_resources', [
        'devices' => [['operation' => 'update', 'id' => $device['id'],
            'expected_revision' => $device['resource_revision'], 'device' => $device]],
        'views' => [],
    ])->assertOk();
    if ($client->get('/api.php?action=load')->assertOk()->getJson()['devices'][0]['location'] !== $value) {
        throw new \RuntimeException('38-codepoint location was corrupted');
    }
    $path = $server->getTempDir() . '/unicode-fallback.zip';
    file_put_contents($path, $client->postJson('/api.php?action=export_backup_zip', [])->assertStatus(200)->getBody());
    $zip = new \ZipArchive();
    if ($zip->open($path) !== true) {
        throw new \RuntimeException('Backup ZIP is invalid');
    }
    try {
        $data = json_decode($zip->getFromName('data/netarium.json'), true, 512, JSON_THROW_ON_ERROR);
        if ($data['tables']['devices'][0]['location'] !== $value) {
            throw new \RuntimeException('Backup location was corrupted');
        }
    } finally {
        $zip->close();
    }
    $preview = $client->postMultipart('/api.php?action=preview_backup_restore', [],
        ['backup_zip' => ['path' => $path, 'filename' => 'unicode.zip', 'type' => 'application/zip']])->assertOk()->getJson();
    $client->postJson('/api.php?action=commit_backup_restore', [
        'restore_token' => $preview['restore_token'], 'confirmation' => 'バックアップから復元',
    ])->assertOk();
    if ($client->get('/api.php?action=load')->assertOk()->getJson()['devices'][0]['location'] !== $value) {
        throw new \RuntimeException('Restored location was corrupted');
    }
} finally {
    $server->stop();
}
PHP;
        foreach (['mb_substr,mb_strlen', 'mb_substr,mb_strlen,iconv_substr,iconv_strlen'] as $disabled) {
            $directory = sys_get_temp_dir() . '/netarium-unicode-fallback-' . bin2hex(random_bytes(8));
            mkdir($directory, 0700);
            $ini = $directory . '/fallback.ini';
            $guard = $directory . '/guard.php';
            $functions = array_unique(array_filter(array_merge(
                explode(',', (string)ini_get('disable_functions')), explode(',', $disabled)
            )));
            file_put_contents($ini, 'disable_functions="' . implode(',', $functions) . '"' . "\n");
            file_put_contents($guard, '<?php foreach (' . var_export(explode(',', $disabled), true)
                . ' as $function) { if (function_exists($function)) { throw new \RuntimeException("Fallback is not active: " . $function); } }');
            $environment = getenv();
            $environment['PHP_INI_SCAN_DIR'] = (getenv('PHP_INI_SCAN_DIR') ?: '') . PATH_SEPARATOR . $directory;
            $environment['NETARIUM_TEST_UNICODE_GUARD'] = $guard;
            try {
                $process = proc_open([PHP_BINARY, '-r', 'require getenv("NETARIUM_TEST_UNICODE_GUARD");' . $script],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment);
                if (!is_resource($process)) {
                    throw new \RuntimeException('Cannot start isolated Unicode regression');
                }
                fclose($pipes[0]);
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), $disabled . ': ' . $output);
            } finally {
                unlink($guard);
                unlink($ini);
                rmdir($directory);
            }
        }
    }

    public function testSaveResourcesCleansLegacyLinkConflictsAndRejectsControlCharsInIpLabel(): void
    {
        $server = new \Netarium\Tests\TestServer();
        $originalClient = $this->client;
        try {
            $server->start();
            $this->client = new TestHttpClient($server->getBaseUrl());
            $this->assertTrue($this->client->login('admin', 'admin123'));
            $db = new PDO('sqlite:' . $server->getDbPath());
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $data = $this->load();
            $view1 = $data['views'][0];
            $view2 = $this->save([], [[
                'operation' => 'create',
                'id' => 991001,
                'view' => ['name' => 'Conflict Cleanup View', 'view_type' => 'topology'],
                'placements' => [],
                'view_link_routes' => [],
                'canvas_notes' => [],
            ]])['views'][0];
            $dev1 = $data['devices'][0];
            $dev2 = $data['devices'][1];
            $dev3 = $data['devices'][2];

            // 追加IP用途に制御文字を含む場合は HTTP 400 で拒否する。
            $badDev = $dev1;
            $badDev['additional_ips'] = [['ip' => '192.0.2.211', 'label' => "bad\x00label", 'sort_order' => 0]];
            $this->client->postJson('/api.php?action=save_resources', [
                'devices' => [['operation' => 'update', 'id' => $badDev['id'], 'expected_revision' => $badDev['resource_revision'], 'device' => $badDev]],
                'views' => [],
            ])->assertStatus(400);

            // legacy_link_conflicts がビュー削除／機器削除に追随して掃除される。
            $stmt = $db->prepare('INSERT INTO legacy_link_conflicts (legacy_link_id, view_id, device_a_id, device_b_id, reason, payload) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([501, $view2['id'], min($dev1['id'], $dev2['id']), max($dev1['id'], $dev2['id']), 'port_collision', '{}']);
            $stmt->execute([502, $view1['id'], min($dev1['id'], $dev3['id']), max($dev1['id'], $dev3['id']), 'port_collision', '{}']);
            $stmt->execute([503, $view1['id'], min($dev1['id'], $dev2['id']), max($dev1['id'], $dev2['id']), 'port_collision', '{}']);

            $this->save(
                [['operation' => 'delete', 'id' => $dev3['id'], 'expected_revision' => $dev3['resource_revision']]],
                [['operation' => 'delete', 'id' => $view2['id'], 'expected_revision' => $view2['resource_revision']]]
            );

            $remaining = $db->query('SELECT legacy_link_id FROM legacy_link_conflicts ORDER BY legacy_link_id')->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame([503], $remaining);

            // 上限超過下でも、既存機器を参照するビュー更新と台数削減は通る。
            $current = $this->load();
            $view = $this->find($current['views'], (int)$view1['id']);
            $view['memo'] = '上限超過時もビューは編集できる';
            $dev2 = $this->find($current['devices'], (int)$dev2['id']);
            $service = new \Netarium\Services\Topology\ResourceSaveService($db);
            $restrictedConfig = ['max_devices' => 1, 'max_views' => 100, 'max_additional_ips_per_device' => 1, 'max_canvas_notes_per_view' => 500];
            $beforeCount = (int)$db->query('SELECT COUNT(*) FROM devices')->fetchColumn();
            $service->save(['devices' => [], 'views' => [$this->viewOperation($current, $view)]], $restrictedConfig);
            $this->assertSame($view['memo'], $this->find($this->load()['views'], (int)$view['id'])['memo']);
            $this->assertSame($beforeCount, (int)$db->query('SELECT COUNT(*) FROM devices')->fetchColumn());
            $service->save([
                'devices' => [['operation' => 'delete', 'id' => $dev2['id'], 'expected_revision' => $dev2['resource_revision']]],
                'views' => [],
            ], $restrictedConfig);
            $this->assertSame($beforeCount - 1, (int)$db->query('SELECT COUNT(*) FROM devices')->fetchColumn());
            try {
                $service->save([
                    'devices' => [[
                        'operation' => 'create',
                        'id' => 992001,
                        'device' => ['name' => 'OverLimitDevice', 'type' => 'switch', 'ip' => '', 'location' => '', 'manufacturer' => '', 'model' => '', 'asset_number' => '', 'serial_number' => '', 'mac_address' => '', 'memo' => ''],
                    ]],
                    'views' => [],
                ], $restrictedConfig);
                $this->fail('Net increase above max_devices must fail');
            } catch (\Netarium\Core\ApiException $e) {
                $this->assertSame(400, $e->getHttpStatus());
            }
        } finally {
            $db = null;
            $this->client = $originalClient;
            $server->stop();
        }
    }
}
