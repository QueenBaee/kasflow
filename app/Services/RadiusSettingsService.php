<?php

namespace App\Services;

use App\Contracts\RadiusCoaTransport;
use App\Models\BillingAuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Throwable;

/**
 * Manages global FreeRADIUS settings in the database with config/env fallback.
 *
 * Scope assumption: settings are global (one shared FreeRADIUS server for all stores).
 */
class RadiusSettingsService
{
    public const GROUP = 'radius';

    private const SECRET_KEYS = [
        'db_password',
        'coa_secret',
    ];

    private const REQUIRED_TABLES = [
        'radcheck',
        'radreply',
        'radusergroup',
        'radgroupcheck',
        'radgroupreply',
        'radacct',
    ];

    /**
     * Effective configuration including decrypted secrets for internal service use only.
     *
     * @return array<string, mixed>
     */
    public function getEffective(): array
    {
        $stored = $this->loadStoredValues();
        $conn = config('radius.connection', 'radius');

        return [
            'db_host' => $stored['db_host'] ?? (string) config("database.connections.{$conn}.host", '127.0.0.1'),
            'db_port' => (int) ($stored['db_port'] ?? config("database.connections.{$conn}.port", 3306)),
            'db_database' => $stored['db_database'] ?? (string) config("database.connections.{$conn}.database", 'radius'),
            'db_username' => $stored['db_username'] ?? (string) config("database.connections.{$conn}.username", 'radius'),
            'db_password' => $stored['db_password'] ?? (string) config("database.connections.{$conn}.password", ''),
            'coa_enabled' => array_key_exists('coa_enabled', $stored)
                ? filter_var($stored['coa_enabled'], FILTER_VALIDATE_BOOLEAN)
                : (bool) config('radius.coa.enabled', true),
            'coa_host' => $stored['coa_host'] ?? (string) config('radius.coa.host', '127.0.0.1'),
            'coa_port' => (int) ($stored['coa_port'] ?? config('radius.coa.port', 3799)),
            'coa_secret' => $stored['coa_secret'] ?? (string) config('radius.coa.secret', ''),
            'service_type' => $stored['service_type'] ?? (string) config('radius.service_type', 'pppoe'),
            'isolation_mode' => $stored['isolation_mode'] ?? (string) config('radius.isolation_mode', 'reject'),
            'grace_period_days' => (int) ($stored['grace_period_days'] ?? config('radius.grace_period_days', 0)),
            'retention_days' => (int) ($stored['retention_days'] ?? config('radius.retention_days', 90)),
        ];
    }

    /**
     * Form-safe values for Inertia props (secrets are never returned).
     *
     * @return array<string, mixed>
     */
    public function getForForm(): array
    {
        $effective = $this->getEffective();

        return [
            'db_host' => $effective['db_host'],
            'db_port' => $effective['db_port'],
            'db_database' => $effective['db_database'],
            'db_username' => $effective['db_username'],
            'has_db_password' => $effective['db_password'] !== '',
            'coa_enabled' => $effective['coa_enabled'],
            'coa_host' => $effective['coa_host'],
            'coa_port' => $effective['coa_port'],
            'has_coa_secret' => $effective['coa_secret'] !== '',
            'service_type' => $effective['service_type'],
            'isolation_mode' => $effective['isolation_mode'],
            'grace_period_days' => $effective['grace_period_days'],
            'retention_days' => $effective['retention_days'],
        ];
    }

    public function hasEffectiveCoaSecret(): bool
    {
        return $this->getEffective()['coa_secret'] !== '';
    }

    /**
     * Masked snapshot suitable for audit logs.
     *
     * @return array<string, mixed>
     */
    public function getMaskedSummary(): array
    {
        $effective = $this->getEffective();
        $effective['db_password'] = $effective['db_password'] !== '' ? '***' : '';
        $effective['coa_secret'] = $effective['coa_secret'] !== '' ? '***' : '';

        return $effective;
    }

    /**
     * Persist settings to database, encrypting secrets and writing an audit log entry.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(array $data, User $actor): void
    {
        DB::transaction(function () use ($data, $actor) {
            $before = $this->getMaskedSummary();
            $lastSettingId = 0;

            $keysToPersist = [
                'db_host',
                'db_port',
                'db_database',
                'db_username',
                'db_password',
                'coa_enabled',
                'coa_host',
                'coa_port',
                'coa_secret',
                'service_type',
                'isolation_mode',
                'grace_period_days',
                'retention_days',
            ];

            foreach ($keysToPersist as $shortKey) {
                if (! array_key_exists($shortKey, $data)) {
                    continue;
                }

                $isSecret = in_array($shortKey, self::SECRET_KEYS, true);
                $incoming = $data[$shortKey];

                // Keep existing secret when password/secret input is left empty on update.
                if ($isSecret && ($incoming === null || $incoming === '')) {
                    continue;
                }

                $setting = Setting::firstOrNew([
                    'key' => self::GROUP.'.'.$shortKey,
                ]);
                $setting->group = self::GROUP;
                $setting->updated_by_user_id = $actor->id;

                $normalized = is_bool($incoming) ? ($incoming ? '1' : '0') : (string) $incoming;
                $setting->setPlainValue($normalized, $isSecret);
                $setting->save();

                $lastSettingId = $setting->id;
            }

            $this->syncRuntimeConnection(forcePurge: true);

            $after = $this->getMaskedSummary();
            $ownerStoreId = $actor->stores()->wherePivot('role', 'owner')->value('stores.id')
                ?? $actor->ownedStores()->value('id');

            if ($ownerStoreId) {
                BillingAuditLog::create([
                    'store_id' => $ownerStoreId,
                    'customer_id' => null,
                    'actor_user_id' => $actor->id,
                    'action' => 'radius_settings.updated',
                    'auditable_type' => Setting::class,
                    'auditable_id' => $lastSettingId,
                    'before_state' => $before,
                    'after_state' => $after,
                    'notes' => 'Updated global FreeRADIUS settings',
                ]);
            }
        });
    }

    /**
     * Resolve the FreeRADIUS database connection with DB-stored settings applied over config/env defaults.
     */
    public function connection(): ConnectionInterface
    {
        $connName = config('radius.connection', 'radius');
        $this->syncRuntimeConnection();

        return DB::connection($connName);
    }

    public function getServiceType(): string
    {
        return (string) $this->getEffective()['service_type'];
    }

    public function getIsolationMode(): string
    {
        return (string) $this->getEffective()['isolation_mode'];
    }

    public function getGracePeriodDays(): int
    {
        return (int) $this->getEffective()['grace_period_days'];
    }

    public function getRetentionDays(): int
    {
        return (int) $this->getEffective()['retention_days'];
    }

    /**
     * @return array{enabled: bool, host: string, port: int, secret: string, timeout: int, nas_ip: ?string}
     */
    public function getCoaConfig(): array
    {
        $effective = $this->getEffective();

        return [
            'enabled' => (bool) $effective['coa_enabled'],
            'host' => (string) $effective['coa_host'],
            'port' => (int) $effective['coa_port'],
            'secret' => (string) $effective['coa_secret'],
            'timeout' => (int) config('radius.coa.timeout', 5),
            'nas_ip' => config('radius.coa.nas_ip'),
        ];
    }

    /**
     * Test (a) RADIUS DB connectivity, (b) rad* table presence, and (c) CoA host UDP reachability.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     overall_ok: bool,
     *     db_connection: array{ok: bool, message: string},
     *     tables: array{ok: bool, items: array<string, bool>, missing: array<int, string>, message: string},
     *     coa: array{ok: bool, skipped?: bool, message: string}
     * }
     */
    public function testConnection(array $input = []): array
    {
        $effective = $this->getEffective();

        $host = (string) ($input['db_host'] ?? $effective['db_host']);
        $port = (int) ($input['db_port'] ?? $effective['db_port']);
        $database = (string) ($input['db_database'] ?? $effective['db_database']);
        $username = (string) ($input['db_username'] ?? $effective['db_username']);
        $password = (! empty($input['db_password'])) ? (string) $input['db_password'] : (string) $effective['db_password'];

        $coaEnabled = array_key_exists('coa_enabled', $input)
            ? filter_var($input['coa_enabled'], FILTER_VALIDATE_BOOLEAN)
            : (bool) $effective['coa_enabled'];
        $coaHost = (string) ($input['coa_host'] ?? $effective['coa_host']);
        $coaPort = (int) ($input['coa_port'] ?? $effective['coa_port']);
        $coaSecret = (! empty($input['coa_secret'])) ? (string) $input['coa_secret'] : (string) $effective['coa_secret'];

        $connName = config('radius.connection', 'radius');
        $driver = config("database.connections.{$connName}.driver", 'mysql');

        $dbResult = ['ok' => false, 'message' => ''];
        $tableItems = array_fill_keys(self::REQUIRED_TABLES, false);
        $missingTables = self::REQUIRED_TABLES;
        $tablesResult = [
            'ok' => false,
            'items' => $tableItems,
            'missing' => $missingTables,
            'message' => 'Tidak dapat memeriksa tabel karena koneksi DB gagal.',
        ];

        $useActiveSqlite = $driver === 'sqlite' && ! array_key_exists('db_host', $input);

        if ($useActiveSqlite) {
            try {
                $conn = DB::connection($connName);
                $conn->select('SELECT 1');
                $dbResult = ['ok' => true, 'message' => 'Koneksi database RADIUS berhasil.'];

                foreach (self::REQUIRED_TABLES as $key) {
                    $tableName = config("radius.tables.{$key}", $key);
                    $exists = Schema::connection($connName)->hasTable($tableName);
                    $tableItems[$key] = $exists;
                }

                $missingTables = array_keys(array_filter($tableItems, fn (bool $exists) => ! $exists));
                $tablesResult = [
                    'ok' => count($missingTables) === 0,
                    'items' => $tableItems,
                    'missing' => $missingTables,
                    'message' => count($missingTables) === 0
                        ? 'Semua tabel FreeRADIUS (6/6) ditemukan.'
                        : 'Tabel belum lengkap. Kurang: '.implode(', ', $missingTables).'.',
                ];
            } catch (Throwable $e) {
                $dbResult = [
                    'ok' => false,
                    'message' => 'Koneksi database RADIUS gagal: '.$this->sanitizeError($e->getMessage(), $password),
                ];
            }
        } else {
            try {
                $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database);
                $pdo = new PDO($dsn, $username, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 3,
                ]);
                $pdo->query('SELECT 1');
                $dbResult = ['ok' => true, 'message' => "Koneksi ke MySQL {$host}:{$port}/{$database} berhasil."];

                $stmt = $pdo->prepare(
                    'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ?'
                );
                $stmt->execute([$database]);
                $existingTables = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));

                foreach (self::REQUIRED_TABLES as $key) {
                    $tableName = config("radius.tables.{$key}", $key);
                    $tableItems[$key] = isset($existingTables[$tableName]);
                }

                $missingTables = array_keys(array_filter($tableItems, fn (bool $exists) => ! $exists));
                $tablesResult = [
                    'ok' => count($missingTables) === 0,
                    'items' => $tableItems,
                    'missing' => $missingTables,
                    'message' => count($missingTables) === 0
                        ? 'Semua tabel FreeRADIUS (6/6) ditemukan.'
                        : 'Tabel belum lengkap. Kurang: '.implode(', ', $missingTables).'.',
                ];
            } catch (Throwable $e) {
                $dbResult = [
                    'ok' => false,
                    'message' => 'Koneksi MySQL RADIUS gagal: '.$this->sanitizeError($e->getMessage(), $password),
                ];
            }
        }

        $coaResult = $this->testCoaEndpoint($coaEnabled, $coaHost, $coaPort, $coaSecret);

        $overallOk = $dbResult['ok'] && $tablesResult['ok'] && $coaResult['ok'];

        return [
            'overall_ok' => $overallOk,
            'db_connection' => $dbResult,
            'tables' => $tablesResult,
            'coa' => $coaResult,
        ];
    }

    /**
     * @return array{ok: bool, skipped?: bool, message: string}
     */
    private function testCoaEndpoint(bool $enabled, string $host, int $port, string $secret): array
    {
        if (! $enabled) {
            return [
                'ok' => true,
                'skipped' => true,
                'message' => 'CoA dinonaktifkan (dilewati).',
            ];
        }

        if (! filter_var($host, FILTER_VALIDATE_IP) && gethostbyname($host) === $host) {
            return [
                'ok' => false,
                'message' => "Host CoA {$host} tidak dapat di-resolve.",
            ];
        }

        $coaService = app(MikrotikCoaService::class);
        $transport = app(RadiusCoaTransport::class);
        $packet = $coaService->buildDisconnectPacket('__kasflow_probe__', $secret);

        $response = $transport->send($host, $port, $packet, 2);
        if ($response !== null && strlen($response) >= 20) {
            return [
                'ok' => true,
                'message' => "CoA host {$host}:{$port} merespons paket UDP.",
            ];
        }

        return [
            'ok' => false,
            'message' => "CoA host {$host}:{$port} tidak merespons UDP (timeout, firewall, atau secret tidak cocok).",
        ];
    }

    private function syncRuntimeConnection(bool $forcePurge = false): void
    {
        $stored = $this->loadStoredValues();
        $hasDbOverrides = count(array_intersect(
            array_keys($stored),
            ['db_host', 'db_port', 'db_database', 'db_username', 'db_password']
        )) > 0;

        if (! $hasDbOverrides) {
            return;
        }

        $connName = config('radius.connection', 'radius');
        $effective = $this->getEffective();

        $current = config("database.connections.{$connName}", []);
        $changed = ($current['host'] ?? null) !== $effective['db_host']
            || (int) ($current['port'] ?? 0) !== $effective['db_port']
            || ($current['database'] ?? null) !== $effective['db_database']
            || ($current['username'] ?? null) !== $effective['db_username']
            || ($current['password'] ?? null) !== $effective['db_password'];

        if ($changed || $forcePurge) {
            config([
                "database.connections.{$connName}.host" => $effective['db_host'],
                "database.connections.{$connName}.port" => $effective['db_port'],
                "database.connections.{$connName}.database" => $effective['db_database'],
                "database.connections.{$connName}.username" => $effective['db_username'],
                "database.connections.{$connName}.password" => $effective['db_password'],
            ]);
            DB::purge($connName);
        }
    }

    /**
     * @return array<string, string>
     */
    private function loadStoredValues(): array
    {
        try {
            if (! Schema::hasTable('settings')) {
                return [];
            }

            $rows = Setting::where('group', self::GROUP)->get();
            $values = [];

            foreach ($rows as $row) {
                $shortKey = str_starts_with($row->key, self::GROUP.'.')
                    ? substr($row->key, strlen(self::GROUP) + 1)
                    : $row->key;

                $decrypted = $row->getDecryptedValue();
                if ($decrypted !== null) {
                    $values[$shortKey] = $decrypted;
                }
            }

            return $values;
        } catch (Throwable) {
            return [];
        }
    }

    private function sanitizeError(string $message, string $secret): string
    {
        if ($secret !== '') {
            return str_replace($secret, '***', $message);
        }

        return $message;
    }
}
